<?php

namespace App\Policies;

use App\Models\Issue;
use App\Models\User;

/**
 * Access to issues over the API. Mirrors the web side: anyone with
 * "view issues" reads the issues they can see (see Issue::scopeVisibleTo),
 * while handling an issue — acknowledging, editing, disposition, corrective
 * actions, resolving and closing — is for people who manage issues.
 */
class IssuePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('view issues');
    }

    public function view(User $user, Issue $issue): bool
    {
        return $user->can('view issues')
            && Issue::query()->visibleTo($user)->whereKey($issue->getKey())->exists();
    }

    public function create(User $user): bool
    {
        return $user->can('create issues');
    }

    public function update(User $user, Issue $issue): bool
    {
        return $user->can('assign issues') && $this->view($user, $issue);
    }

    /** Acknowledge, resolve, record the disposition, manage corrective actions. */
    public function manage(User $user, Issue $issue): bool
    {
        return $user->can('resolve issues') && $this->view($user, $issue);
    }

    public function close(User $user, Issue $issue): bool
    {
        return $user->can('close issues') && $this->view($user, $issue);
    }

    public function delete(User $user, Issue $issue): bool
    {
        return $user->hasRole('Admin') && $this->view($user, $issue);
    }
}
