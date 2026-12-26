<?php

namespace App\Policies;

use App\Models\EmployeeActivity;
use App\Models\User;

/**
 * Employee time records feed payroll and the production cost report, so only
 * the people who run the team may write them. Everyone else sees their own
 * timeline, through the worker record linked to their account, and nothing
 * else.
 */
class EmployeeActivityPolicy
{
    private const MANAGERS = ['Admin', 'Supervisor'];

    /** Every signed-in user may list; the controller narrows non-managers to their own worker. */
    public function viewAny(User $user): bool
    {
        return true;
    }

    /** Whether the user sees every worker's records, not just their own. */
    public function viewAll(User $user): bool
    {
        return $user->hasAnyRole(self::MANAGERS);
    }

    public function view(User $user, EmployeeActivity $activity): bool
    {
        if ($this->viewAll($user)) {
            return true;
        }

        return $user->worker_id !== null && $user->worker_id === $activity->worker_id;
    }

    public function create(User $user): bool
    {
        return $user->hasAnyRole(self::MANAGERS);
    }

    public function update(User $user, EmployeeActivity $activity): bool
    {
        return $user->hasAnyRole(self::MANAGERS);
    }

    public function delete(User $user, EmployeeActivity $activity): bool
    {
        return $user->hasAnyRole(self::MANAGERS);
    }
}
