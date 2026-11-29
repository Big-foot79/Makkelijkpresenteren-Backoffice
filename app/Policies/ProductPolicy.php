<?php

namespace App\Policies;

use App\Models\Product;
use App\Models\User;

/** Everyone may look at and edit products; only concepts that are not in the shop can be deleted. */
class ProductPolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, Product $product): bool
    {
        return true;
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, Product $product): bool
    {
        return $user->is_active;
    }

    /** Only a concept that never reached the shop; a shop product is phased out and archived instead. */
    public function delete(User $user, Product $product): bool
    {
        return $user->is_active && $product->woo_id === null;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
