<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\TradeItem;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Foundation\Auth\User as AuthUser;

/** The items sold and bought: one permission for both lists. */
class TradeItemPolicy
{
    use HandlesAuthorization;

    public function viewAny(AuthUser $authUser): bool
    {
        return $authUser->can('ViewAny:TradeItem');
    }

    public function view(AuthUser $authUser, TradeItem $tradeItem): bool
    {
        return $authUser->can('View:TradeItem');
    }

    public function create(AuthUser $authUser): bool
    {
        return $authUser->can('Create:TradeItem');
    }

    public function update(AuthUser $authUser, TradeItem $tradeItem): bool
    {
        return $authUser->can('Update:TradeItem');
    }

    public function delete(AuthUser $authUser, TradeItem $tradeItem): bool
    {
        return $authUser->can('Delete:TradeItem');
    }

    public function restore(AuthUser $authUser, TradeItem $tradeItem): bool
    {
        return $authUser->can('Restore:TradeItem');
    }

    public function forceDelete(AuthUser $authUser, TradeItem $tradeItem): bool
    {
        return $authUser->can('ForceDelete:TradeItem');
    }

    public function forceDeleteAny(AuthUser $authUser): bool
    {
        return $authUser->can('ForceDeleteAny:TradeItem');
    }

    public function restoreAny(AuthUser $authUser): bool
    {
        return $authUser->can('RestoreAny:TradeItem');
    }

    public function replicate(AuthUser $authUser, TradeItem $tradeItem): bool
    {
        return $authUser->can('Replicate:TradeItem');
    }

    public function reorder(AuthUser $authUser): bool
    {
        return $authUser->can('Reorder:TradeItem');
    }
}
