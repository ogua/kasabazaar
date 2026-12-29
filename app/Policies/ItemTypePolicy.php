<?php

namespace App\Policies;

use App\Models\ItemType;
use App\Models\User;
use Illuminate\Auth\Access\HandlesAuthorization;

/**
 * Item types are part of the product catalogue, so whoever manages products manages them.
 */
class ItemTypePolicy
{
    use HandlesAuthorization;

    public function viewAny(User $user): bool
    {
        return $user->can('view_any_product');
    }

    public function view(User $user, ItemType $itemType): bool
    {
        return $user->can('view_product');
    }

    public function create(User $user): bool
    {
        return $user->can('create_product');
    }

    public function update(User $user, ItemType $itemType): bool
    {
        return $user->can('update_product');
    }

    public function delete(User $user, ItemType $itemType): bool
    {
        return $user->can('delete_product');
    }

    public function deleteAny(User $user): bool
    {
        return $user->can('delete_any_product');
    }
}
