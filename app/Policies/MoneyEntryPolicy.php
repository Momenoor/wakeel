<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\MoneyEntry;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Foundation\Auth\User as AuthUser;

/** Preparing, approving, posting and cancelling a receipt or a payment are each an ability of its own. What is no longer a draft is not changed or deleted, whoever asks. */
class MoneyEntryPolicy
{
    use HandlesAuthorization;

    public function viewAny(AuthUser $authUser): bool
    {
        return $authUser->can('ViewAny:MoneyEntry');
    }

    public function view(AuthUser $authUser, MoneyEntry $moneyEntry): bool
    {
        return $authUser->can('View:MoneyEntry');
    }

    public function create(AuthUser $authUser): bool
    {
        return $authUser->can('Create:MoneyEntry');
    }

    public function update(AuthUser $authUser, MoneyEntry $moneyEntry): bool
    {
        return $moneyEntry->isDraft() && $authUser->can('Update:MoneyEntry');
    }

    public function delete(AuthUser $authUser, MoneyEntry $moneyEntry): bool
    {
        return $moneyEntry->isDraft() && $authUser->can('Delete:MoneyEntry');
    }

    public function restore(AuthUser $authUser, MoneyEntry $moneyEntry): bool
    {
        return $authUser->can('Restore:MoneyEntry');
    }

    public function forceDelete(AuthUser $authUser, MoneyEntry $moneyEntry): bool
    {
        return $authUser->can('ForceDelete:MoneyEntry');
    }

    public function forceDeleteAny(AuthUser $authUser): bool
    {
        return $authUser->can('ForceDeleteAny:MoneyEntry');
    }

    public function restoreAny(AuthUser $authUser): bool
    {
        return $authUser->can('RestoreAny:MoneyEntry');
    }

    public function replicate(AuthUser $authUser, MoneyEntry $moneyEntry): bool
    {
        return $authUser->can('Replicate:MoneyEntry');
    }

    public function reorder(AuthUser $authUser): bool
    {
        return $authUser->can('Reorder:MoneyEntry');
    }

    public function approve(AuthUser $authUser, MoneyEntry $moneyEntry): bool
    {
        return $authUser->can('Approve:MoneyEntry');
    }

    public function post(AuthUser $authUser, MoneyEntry $moneyEntry): bool
    {
        return $authUser->can('Post:MoneyEntry');
    }

    public function cancel(AuthUser $authUser, MoneyEntry $moneyEntry): bool
    {
        return $authUser->can('Cancel:MoneyEntry');
    }
}
