<?php

namespace App\Http\Controllers\Web\Admin;

use App\Extension\HookRegistry;
use App\Http\Controllers\Controller;
use App\Http\Requests\StoreUserRequest;
use App\Http\Requests\UpdateUserRequest;
use App\Models\AuditLog;
use App\Models\User;
use App\Models\Worker;
use App\Models\Workstation;
use App\Support\AccountRights;
use App\Support\InspectionPermissions;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

class UserManagementController extends Controller
{
    private const FIELDS_HOOK = 'display.admin.users.form.fields';

    private const SAVED_HOOK = 'persist.admin.users';

    /**
     * Display a listing of users. Rows live-sync via the `users` shape (safe
     * columns only); role + workstation names come as props keyed by id.
     */
    public function index()
    {
        return Inertia::render('admin/users/Index', [
            ...$this->listProps(),
            'formOptions' => Inertia::optional(fn () => $this->formData()),
        ]);
    }

    /** @return array<string, mixed> */
    private function listProps(): array
    {
        return [
            'userRoles' => User::with('roles')->get(['id'])
                ->mapWithKeys(fn (User $user) => [$user->id => $this->roleNames($user)->implode(', ') ?: null]),
            'workstationNames' => Workstation::pluck('name', 'id'),
            'workerCodes' => $this->linkedWorkerCodes(),
            'currentUserId' => auth()->id(),
            // Saving or deleting these is refused, so the list does not offer it.
            // Not worked out again when the page only asks for something else.
            'outOfReach' => fn () => AccountRights::outOfReach(auth()->user()),
        ];
    }

    /**
     * The account's roles, always in the same order: the form shows the first
     * one, and saving compares against it.
     *
     * @return \Illuminate\Support\Collection<int, string>
     */
    private function roleNames(User $user): \Illuminate\Support\Collection
    {
        return $user->roles->pluck('name')->sort()->values();
    }

    /**
     * Show the form for creating a new user
     */
    public function create()
    {
        $options = $this->formData();

        return Inertia::render('admin/users/Create', array_merge($options, [
            'formOptions' => $options,
            ...$this->listProps(),
        ]));
    }

    public function show(User $user)
    {
        return redirect()->route('admin.users.edit', $user);
    }

    private function workforce(): \App\Extension\Contracts\WorkforceProvider
    {
        return app(\App\Extension\Contracts\WorkforceProvider::class);
    }

    /**
     * Fields an installed module contributes to this form.
     *
     * Empty on a community install, where the prop is `{}` and ModuleFields
     * renders nothing. A module ships no JSX of its own — see HookRegistry.
     *
     * @return array<string, list<array<string, mixed>>>
     */
    private function moduleFields(?User $user = null): array
    {
        return app(HookRegistry::class)->renderMany(
            [self::FIELDS_HOOK],
            ['user' => $user, 'worker' => $user?->worker],
        );
    }

    /**
     * Shared option lists for the create/edit forms.
     *
     * Takes the record so module contributions are resolved once, against it —
     * resolving them here without it and again in edit() would run a module's
     * callback twice, the first time with no record to read.
     */
    private function formData(?User $user = null): array
    {
        return [
            'hooks' => $this->moduleFields($user),
            'roles' => AccountRights::assignableRoles(auth()->user(), $user),
            'workstations' => Workstation::with('line:id,name')->orderBy('name')->get(['id', 'name', 'line_id'])
                ->map(fn ($w) => ['id' => $w->id, 'name' => $w->line ? "{$w->name} ({$w->line->name})" : $w->name]),
            // Crews, wage groups and skills are workforce administration, which
            // not every installation records. Asked through the contract rather
            // than queried here, so a system without them simply offers no such
            // pickers instead of failing on missing tables.
            'crews' => $this->workforce()->crewOptions(),
            'wageGroups' => $this->workforce()->wageGroupOptions(),
            'skills' => $this->workforce()->skillOptions(),
            // Workers an account can be linked to: those without a live one.
            'linkableWorkers' => Worker::whereDoesntHave('user')->orderBy('name')->get(['id', 'code', 'name']),
            // Per-person permissions the form can grant, and which of them each
            // role already carries (so the form can show them as inherited).
            'grantablePermissions' => collect(InspectionPermissions::options())
                ->filter(fn (array $option) => AccountRights::mayGrant(auth()->user(), $option['key'], $user))->values()->all(),
            'rolePermissions' => Role::with('permissions')->get()->mapWithKeys(fn (Role $role) => [
                $role->name => $role->permissions->pluck('name')->intersect(InspectionPermissions::ALL)->values()->all(),
            ]),
        ];
    }

    /**
     * Worker codes of linked accounts, keyed by worker id, for the list's
     * Worker column. The synced `users` rows carry only the id.
     */
    private function linkedWorkerCodes(): \Illuminate\Support\Collection
    {
        return Worker::whereIn('id', User::whereNotNull('worker_id')->select('worker_id'))->pluck('code', 'id');
    }

    /**
     * Replace the person's direct grants of the permissions this form manages.
     *
     * Revoke-then-give rather than syncPermissions(): the latter would also
     * drop any direct permission a module granted that this form knows nothing
     * about.
     *
     * @param  list<string>  $permissions
     */
    private function syncGrantedPermissions(User $user, array $permissions): void
    {
        $user->revokePermissionTo(
            $user->getDirectPermissions()->pluck('name')->intersect(InspectionPermissions::ALL)->all()
        );
        if ($permissions !== []) {
            // findOrCreate: the seeder creates them on boot, but a grant must
            // not fail on an installation that has not re-seeded yet.
            $user->givePermissionTo(array_map(
                fn (string $name) => Permission::findOrCreate($name, 'web'),
                $permissions,
            ));
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    /**
     * Store a newly created user
     */
    public function store(StoreUserRequest $request)
    {
        $validated = $request->validated();

        $this->guardWorkerLinkRace(fn () => DB::transaction(function () use ($request, $validated) {
            $user = User::create([
                'name' => $validated['name'],
                'username' => $validated['username'],
                'email' => $validated['email'],
                'password' => Hash::make($validated['password']),
                'account_type' => $validated['account_type'],
                'workstation_id' => $validated['workstation_id'] ?? null,
                'force_password_change' => $request->boolean('force_password_change'),
            ]);

            if ($validated['account_type'] === 'user' && ! empty($validated['role'])) {
                $user->assignRole($validated['role']);
            } elseif ($validated['account_type'] === 'workstation') {
                $user->assignRole('Operator');
            }

            $this->syncGrantedPermissions($user, $validated['permissions'] ?? []);

            // Link a worker that already exists in HR; the worker row is HR's
            // and stays as it is.
            if ($validated['account_type'] === 'user' && ! empty($validated['worker_id'])) {
                $this->linkWorker($user, (int) $validated['worker_id']);
            } elseif (! empty($validated['worker_code']) && $validated['account_type'] === 'user') {
                // Create worker profile when code is provided and account is personal
                $worker = Worker::create([
                    'code' => $validated['worker_code'],
                    'name' => $validated['name'],
                    'email' => $validated['email'],
                    'phone' => $validated['worker_phone'] ?? null,
                    'crew_id' => $validated['worker_crew_id'] ?? null,
                    'wage_group_id' => $validated['worker_wage_group_id'] ?? null,
                    'is_active' => true,
                ]);

                if (Worker::hasModuleRelation('skills')) {
                    $worker->skills()->sync(
                        collect($request->input('skills', []))
                            ->mapWithKeys(fn ($s) => [$s['id'] => ['level' => $s['level'] ?? 1]])
                    );
                }

                $user->update(['worker_id' => $worker->id]);
            }

            // Inside the transaction on purpose: a module's write belongs to the
            // same unit of work as the account it hangs off.
            app(HookRegistry::class)->dispatch(self::SAVED_HOOK, [
                'action' => 'store',
                'user' => $user,
                'worker' => $user->worker,
                'input' => $validated,
            ]);
        }));

        return redirect()->route('admin.users.index')
            ->with('success', __('Account created successfully.'));
    }

    /**
     * Show the form for editing a user
     */
    public function edit(User $user)
    {
        if ($refused = $this->refuseStrongerAccount($user)) {
            return $refused;
        }

        $user->load(Worker::hasModuleRelation('skills') ? 'worker.skills' : 'worker');

        return Inertia::render('admin/users/Edit', array_merge($this->formData($user), [
            'assignments' => [
                'lines' => $user->lines()->get(['lines.id', 'lines.name'])->map(fn ($line) => $line->only('id', 'name')),
                'station' => ($user->worker?->workstation ?? $user->workstation)?->only('id', 'name', 'line_id'),
            ],
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'username' => $user->username,
                'email' => $user->email,
                'account_type' => $user->account_type,
                'workstation_id' => $user->workstation_id,
                'force_password_change' => (bool) $user->force_password_change,
                'role' => $this->roleNames($user)->first(),
                'other_roles' => $this->roleNames($user)->slice(1)->values(),
                // Their own roles: update() leaves them alone.
                'role_locked' => $user->is(auth()->user()) && ! auth()->user()->hasRole('Admin'),
                'permissions' => $user->getDirectPermissions()->pluck('name')->intersect(InspectionPermissions::ALL)->values()->all(),
                'worker' => $user->worker ? [
                    'id' => $user->worker->id,
                    'code' => $user->worker->code,
                    'name' => $user->worker->name,
                    'phone' => $user->worker->phone,
                    'crew_id' => $user->worker->crew_id,
                    'wage_group_id' => $user->worker->wage_group_id,
                    'skills' => Worker::hasModuleRelation('skills')
                        ? $user->worker->skills->map(fn ($s) => ['id' => $s->id, 'level' => $s->pivot->level ?? 1])
                        : [],
                ] : null,
            ],
        ]));
    }

    /**
     * Update the specified user
     */
    public function update(UpdateUserRequest $request, User $user)
    {
        $validated = $request->validated();

        $updateData = [
            'name' => $validated['name'],
            'username' => $validated['username'],
            'email' => $validated['email'],
            'account_type' => $validated['account_type'],
            'workstation_id' => $validated['workstation_id'] ?? null,
            'force_password_change' => $request->boolean('force_password_change'),
        ];

        $passwordChanged = ! empty($validated['password']);

        if ($passwordChanged) {
            $updateData['password'] = Hash::make($validated['password']);
        }

        $this->guardWorkerLinkRace(fn () => DB::transaction(function () use ($request, $user, $validated, $updateData, $passwordChanged) {
            $user->update($updateData);

            // An administrator setting somebody's password is almost always a
            // response to something — a leak, a departure, a suspected
            // compromise. Leaving their tokens alive would mean the reset
            // changed nothing for whoever already held one. Browser sessions
            // are ended by AuthenticateSession, which compares against the
            // hash this update just replaced.
            if ($passwordChanged) {
                $user->tokens()->delete();
            }

            if ($user->is($request->user()) && ! $request->user()->hasRole('Admin')) {
                // Only an administrator changes their own roles.
            } elseif ($validated['account_type'] === 'user' && ! empty($validated['role'])) {
                // The form shows one role. Sent back unchanged, it says nothing
                // about the others, so they stay. A different one replaces them
                // all, as the form says.
                if ($validated['role'] !== $this->roleNames($user)->first()) {
                    $user->syncRoles([$validated['role']]);
                }
            } elseif ($validated['account_type'] === 'workstation') {
                $user->syncRoles(['Operator']);
            } else {
                $user->syncRoles([]);
            }

            // Only when the form sent the field, so a client that does not know
            // about it cannot silently revoke a grant.
            // A workstation login never keeps personal quality grants, also
            // when an existing personal account is turned into one.
            if ($validated['account_type'] === 'workstation') {
                $this->syncGrantedPermissions($user, []);
            } elseif (array_key_exists('permissions', $validated)) {
                $this->syncGrantedPermissions($user, $validated['permissions'] ?? []);
            }

            if ($validated['account_type'] === 'user' && ! empty($validated['worker_id'])) {
                if ((int) $validated['worker_id'] !== $user->worker_id) {
                    $this->linkWorker($user, (int) $validated['worker_id']);
                }
            } elseif ($validated['account_type'] === 'user' && ! empty($validated['worker_code'])) {
                $workerData = [
                    'code' => $validated['worker_code'],
                    'phone' => $validated['worker_phone'] ?? null,
                    'crew_id' => $validated['worker_crew_id'] ?? null,
                    'wage_group_id' => $validated['worker_wage_group_id'] ?? null,
                ];

                if ($user->worker) {
                    // Only the fields this form shows. Name and email belong to
                    // the worker record in HR — it may well predate the account
                    // and have been linked to it — so editing the account must
                    // not rename the person or replace their email there.
                    $user->worker->update($workerData);
                    $worker = $user->worker;
                } else {
                    $worker = Worker::create(array_merge($workerData, [
                        'name' => $validated['name'],
                        'email' => $validated['email'],
                        'is_active' => true,
                    ]));
                    $user->update(['worker_id' => $worker->id]);
                }

                if (Worker::hasModuleRelation('skills')) {
                    $worker->skills()->sync(
                        collect($request->input('skills', []))
                            ->mapWithKeys(fn ($s) => [$s['id'] => ['level' => $s['level'] ?? 1]])
                    );
                }
            }

            app(HookRegistry::class)->dispatch(self::SAVED_HOOK, [
                'action' => 'update',
                'user' => $user,
                'worker' => $user->fresh()->worker,
                'input' => $validated,
            ]);
        }));

        return redirect()->route('admin.users.index')
            ->with('success', 'Account updated successfully.');
    }

    /**
     * Detach the worker profile from this account. The worker stays in HR,
     * only without an account.
     */
    public function unlinkWorker(User $user)
    {
        if ($refused = $this->refuseStrongerAccount($user)) {
            return $refused;
        }

        if ($user->worker_id === null) {
            return redirect()->route('admin.users.edit', $user)
                ->with('error', __('This account has no worker profile.'));
        }

        $workerId = $user->worker_id;
        $user->update(['worker_id' => null]);
        $this->recordWorkerLink($user, 'worker_unlinked', $workerId, null);

        return redirect()->route('admin.users.edit', $user)
            ->with('success', __('Worker profile unlinked. The worker record was kept.'));
    }

    /**
     * Point the account at an existing worker. The worker row is HR's and stays
     * as it is; only the link changes, and that is recorded.
     */
    private function linkWorker(User $user, int $workerId): void
    {
        $previous = $user->worker_id;
        $user->update(['worker_id' => $workerId]);
        $this->recordWorkerLink($user, 'worker_linked', $previous, $workerId);
    }

    /**
     * Linking decides whose actions a worker's records are attributed to, so
     * every change goes to the audit log — ids only, no personal data.
     */
    private function recordWorkerLink(User $user, string $action, ?int $before, ?int $after): void
    {
        AuditLog::create([
            'user_id' => auth()->id(),
            'entity_type' => User::class,
            'entity_id' => $user->id,
            'action' => $action,
            'before_state' => ['worker_id' => $before],
            'after_state' => ['worker_id' => $after],
        ]);
    }

    /**
     * Two admins linking the same worker at once both pass validation; the
     * partial unique index then refuses the second write. Report that as the
     * same validation error the Form Request gives, not as a server error.
     *
     * @template T
     *
     * @param  callable(): T  $write
     * @return T
     */
    private function guardWorkerLinkRace(callable $write): mixed
    {
        try {
            return $write();
        } catch (UniqueConstraintViolationException $e) {
            if (! str_contains($e->getMessage(), 'worker_id')) {
                throw $e;
            }

            throw ValidationException::withMessages([
                'worker_id' => __('This worker already has a user account.'),
            ]);
        }
    }

    /** Back to the list when the account holds rights the signed-in person does not. */
    private function refuseStrongerAccount(User $user): ?RedirectResponse
    {
        return AccountRights::mayManage(auth()->user(), $user) ? null : redirect()->route('admin.users.index')
            ->with('error', __('This account has rights you do not have. Only an administrator can change it.'));
    }

    /**
     * Remove the specified user
     */
    public function destroy(User $user)
    {
        if ($user->id === auth()->id()) {
            return redirect()->route('admin.users.index')
                ->with('error', 'You cannot delete your own account.');
        }
        if ($refused = $this->refuseStrongerAccount($user)) {
            return $refused;
        }

        $user->delete();

        return redirect()->route('admin.users.index')
            ->with('success', 'User deleted successfully.');
    }
}
