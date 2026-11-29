<?php

namespace App\Policies;

use App\Models\ContentFinding;
use App\Models\User;

/** Findings are made by the check; people may look at them and ignore them. */
class ContentFindingPolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, ContentFinding $finding): bool
    {
        return true;
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, ContentFinding $finding): bool
    {
        return $user->is_active;
    }

    public function delete(User $user, ContentFinding $finding): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
