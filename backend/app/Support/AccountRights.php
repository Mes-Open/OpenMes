<?php

namespace App\Support;

use App\Models\User;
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
 * Administrators may do everything.
 */
final class AccountRights
{
    /** May this person change the account: its details, password, role, or delete it? */
    public static function mayManage(User $editor, User $account): bool
    {
        if ($editor->hasRole('Admin') || $editor->is($account)) {
            return true;
        }

        return ! $account->hasRole('Admin')
            && self::missing($editor, $account->getAllPermissions()->pluck('name')) === [];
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

    /** May this person grant the permission? One the account already holds directly may stay. */
    public static function mayGrant(User $editor, string $permission, ?User $account = null): bool
    {
        return $editor->hasRole('Admin')
            || self::missing($editor, collect([$permission])) === []
            || ($account?->getDirectPermissions()->contains('name', $permission) ?? false);
    }

    private static function coversRole(User $editor, string $role): bool
    {
        if ($role === 'Admin') {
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
        return $permissions->diff($editor->getAllPermissions()->pluck('name'))->values()->all();
    }
}
