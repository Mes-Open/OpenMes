<?php

namespace App\Policies;

use App\Models\EmployeeActivityCustomType;
use App\Models\User;

/** The activity-type catalogue is tenant-wide configuration: Admin only. */
class EmployeeActivityCustomTypePolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function create(User $user): bool
    {
        return $user->hasRole('Admin');
    }

    public function update(User $user, EmployeeActivityCustomType $type): bool
    {
        return $user->hasRole('Admin');
    }

    public function delete(User $user, EmployeeActivityCustomType $type): bool
    {
        return $user->hasRole('Admin');
    }
}
