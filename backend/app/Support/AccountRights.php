<?php

namespace App\Support;

use App\Models\User;
use App\Models\Workstation;
use Illuminate\Support\Collection;
use Spatie\Permission\Models\Role;

/**
 * What someone may do to accounts through user administration.
 *
 * The `admin` tab can be granted to people who are not administrators. Nobody
 * may hand out, or take over, rights they do not hold themselves: otherwise
 * opening the user form would be the same as being an administrator. Setting an
 * account's password or sign-in details is taking it over.
 *
 * Rights come from three places, and all of them count:
 *  - permissions;
 *  - the role itself. Much of the application, and any module, checks a role by
 *    its name, so a role can open screens without a single permission;
 *  - production lines. Everyone but administrators and supervisors works only
 *    on the lines they are assigned to.
 *
 * Administrators may do everything.
 */
final class AccountRights
{
    /** Roles that can do everything another role can: holding one counts as holding the other. */
    private const INCLUDES = ['Supervisor' => ['Operator']];

    /**
     * May this person change the account: its details, password, role, or delete it?
     *
     * @param  Collection<int, int>|null  $lineIds  the editor's lines, when already read
     */
    public static function mayManage(User $editor, User $account, ?Collection $lineIds = null): bool
    {
        if ($editor->hasRole('Admin') || $editor->is($account)) {
            return true;
        }

        return $account->roles->every(fn (Role $role) => self::holdsRole($editor, $role->name))
            && self::missing($editor, $account->getAllPermissions()->pluck('name')) === []
            && self::reachesLines($editor, ($account->relationLoaded('lines') ? $account->lines->pluck('id') : $account->lines()->pluck('lines.id'))
                ->push($account->workstation?->line_id), $lineIds);
    }

    /**
     * Accounts this person may not change or delete, for the list.
     *
     * @return list<int>
     */
    public static function outOfReach(User $editor): array
    {
        if ($editor->hasRole('Admin')) {
            return [];
        }

        $lineIds = $editor->lines()->pluck('lines.id');

        return User::with(['roles.permissions', 'permissions', 'lines:lines.id', 'workstation:id,line_id'])->orderBy('id')->get()
            ->reject(fn (User $account) => self::mayManage($editor, $account, $lineIds))
            ->values() // a list, or the page gets an object
            ->modelKeys();
    }

    /**
     * May this person give the account this role? The one it already has may
     * always be sent back unchanged; nobody but an administrator changes their
     * own.
     */
    public static function mayAssignRole(User $editor, string $role, ?User $account = null): bool
    {
        if ($editor->hasRole('Admin') || $account?->hasRole($role)) {
            return true;
        }

        return ! ($account && $editor->is($account)) && self::coversRole($editor, $role);
    }

    /**
     * The roles to offer this person in the form.
     *
     * @return Collection<int, string>
     */
    public static function assignableRoles(User $editor, ?User $account = null): Collection
    {
        return Role::orderBy('name')->pluck('name')
            ->filter(fn (string $role) => self::mayAssignRole($editor, $role, $account))
            ->values();
    }

    /**
     * May this person grant the permission? One the account already holds
     * directly may stay. Nobody but an administrator adds one to their own
     * account: it would outlive the role it came from.
     */
    public static function mayGrant(User $editor, string $permission, ?User $account = null): bool
    {
        if ($editor->hasRole('Admin') || $account?->getDirectPermissions()->contains('name', $permission)) {
            return true;
        }

        return ! ($account && $editor->is($account)) && self::missing($editor, collect([$permission])) === [];
    }

    /** May this person create or change a login for this workstation? It works on that workstation's line. */
    public static function mayUseWorkstation(User $editor, int $workstationId): bool
    {
        return self::reachesLines($editor, Workstation::whereKey($workstationId)->pluck('line_id'));
    }

    private static function holdsRole(User $editor, string $role): bool
    {
        return $editor->roles->contains(
            fn (Role $held) => $held->name === $role || in_array($role, self::INCLUDES[$held->name] ?? [], true)
        );
    }

    /**
     * @param  Collection<int, int|null>  $lineIds
     * @param  Collection<int, int>|null  $own  the editor's lines, when already read
     */
    private static function reachesLines(User $editor, Collection $lineIds, ?Collection $own = null): bool
    {
        return $editor->hasAnyRole(['Admin', 'Supervisor'])
            || $lineIds->filter()->diff($own ?? $editor->lines()->pluck('lines.id'))->isEmpty();
    }

    private static function coversRole(User $editor, string $role): bool
    {
        if (! self::holdsRole($editor, $role)) {
            return false;
        }
        $found = Role::with('permissions')->where('name', $role)->where('guard_name', 'web')->first();

        return $found !== null && self::missing($editor, $found->permissions->pluck('name')) === [];
    }

    /**
     * @param  Collection<int, string>  $permissions
     * @return list<string> those the editor does not hold
     */
    private static function missing(User $editor, Collection $permissions): array
    {
        $held = $editor->getAllPermissions()->pluck('name');
        if ($held->contains(InspectionPermissions::DISPOSITION)) {
            $held->push(InspectionPermissions::PERFORM); // included in it, see InspectionPermissions
        }

        return $permissions->diff($held)->values()->all();
    }
}
