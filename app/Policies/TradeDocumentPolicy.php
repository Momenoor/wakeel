<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\TradeDocument;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Foundation\Auth\User as AuthUser;

/** Preparing, issuing or posting, and cancelling an invoice or a bill are each an ability of its own. What is no longer a draft is not changed or deleted, whoever asks. */
class TradeDocumentPolicy
{
    use HandlesAuthorization;

    public function viewAny(AuthUser $authUser): bool
    {
        return $authUser->can('ViewAny:TradeDocument');
    }

    public function view(AuthUser $authUser, TradeDocument $tradeDocument): bool
    {
        return $authUser->can('View:TradeDocument');
    }

    public function create(AuthUser $authUser): bool
    {
        return $authUser->can('Create:TradeDocument');
    }

    public function update(AuthUser $authUser, TradeDocument $tradeDocument): bool
    {
        return $tradeDocument->isDraft() && $authUser->can('Update:TradeDocument');
    }

    public function delete(AuthUser $authUser, TradeDocument $tradeDocument): bool
    {
        return $tradeDocument->isDraft() && $authUser->can('Delete:TradeDocument');
    }

    public function restore(AuthUser $authUser, TradeDocument $tradeDocument): bool
    {
        return $authUser->can('Restore:TradeDocument');
    }

    public function forceDelete(AuthUser $authUser, TradeDocument $tradeDocument): bool
    {
        return $authUser->can('ForceDelete:TradeDocument');
    }

    public function forceDeleteAny(AuthUser $authUser): bool
    {
        return $authUser->can('ForceDeleteAny:TradeDocument');
    }

    public function restoreAny(AuthUser $authUser): bool
    {
        return $authUser->can('RestoreAny:TradeDocument');
    }

    public function replicate(AuthUser $authUser, TradeDocument $tradeDocument): bool
    {
        return $authUser->can('Replicate:TradeDocument');
    }

    public function reorder(AuthUser $authUser): bool
    {
        return $authUser->can('Reorder:TradeDocument');
    }

    public function post(AuthUser $authUser, TradeDocument $tradeDocument): bool
    {
        return $authUser->can('Post:TradeDocument');
    }

    public function cancel(AuthUser $authUser, TradeDocument $tradeDocument): bool
    {
        return $authUser->can('Cancel:TradeDocument');
    }
}
