<?php

namespace App\Policies;

use App\Models\AttributeMapping;
use App\Models\User;

/** Everyone sees the mapping; administrators change it. */
class AttributeMappingPolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, AttributeMapping $mapping): bool
    {
        return true;
    }

    public function create(User $user): bool
    {
        return $user->isAdmin();
    }

    public function update(User $user, AttributeMapping $mapping): bool
    {
        return $user->isAdmin();
    }

    public function delete(User $user, AttributeMapping $mapping): bool
    {
        return $user->isAdmin();
    }

    public function deleteAny(User $user): bool
    {
        return $user->isAdmin();
    }

    public function reorder(User $user): bool
    {
        return $user->isAdmin();
    }
}
