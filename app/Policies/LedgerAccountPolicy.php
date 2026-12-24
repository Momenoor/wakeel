<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\LedgerAccount;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Foundation\Auth\User as AuthUser;

/** The chart of accounts. */
class LedgerAccountPolicy
{
    use HandlesAuthorization;

    public function viewAny(AuthUser $authUser): bool
    {
        return $authUser->can('ViewAny:LedgerAccount');
    }

    public function view(AuthUser $authUser, LedgerAccount $ledgerAccount): bool
    {
        return $authUser->can('View:LedgerAccount');
    }

    public function create(AuthUser $authUser): bool
    {
        return $authUser->can('Create:LedgerAccount');
    }

    public function update(AuthUser $authUser, LedgerAccount $ledgerAccount): bool
    {
        return $authUser->can('Update:LedgerAccount');
    }

    public function delete(AuthUser $authUser, LedgerAccount $ledgerAccount): bool
    {
        return $authUser->can('Delete:LedgerAccount');
    }

    public function restore(AuthUser $authUser, LedgerAccount $ledgerAccount): bool
    {
        return $authUser->can('Restore:LedgerAccount');
    }

    public function forceDelete(AuthUser $authUser, LedgerAccount $ledgerAccount): bool
    {
        return $authUser->can('ForceDelete:LedgerAccount');
    }

    public function forceDeleteAny(AuthUser $authUser): bool
    {
        return $authUser->can('ForceDeleteAny:LedgerAccount');
    }

    public function restoreAny(AuthUser $authUser): bool
    {
        return $authUser->can('RestoreAny:LedgerAccount');
    }

    public function replicate(AuthUser $authUser, LedgerAccount $ledgerAccount): bool
    {
        return $authUser->can('Replicate:LedgerAccount');
    }

    public function reorder(AuthUser $authUser): bool
    {
        return $authUser->can('Reorder:LedgerAccount');
    }
}
