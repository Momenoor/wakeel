<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\JournalVoucher;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Foundation\Auth\User as AuthUser;

/** Preparing, approving, posting and reversing a voucher are each an ability of its own. What is no longer a draft is not changed or deleted, whoever asks. */
class JournalVoucherPolicy
{
    use HandlesAuthorization;

    public function viewAny(AuthUser $authUser): bool
    {
        return $authUser->can('ViewAny:JournalVoucher');
    }

    public function view(AuthUser $authUser, JournalVoucher $journalVoucher): bool
    {
        return $authUser->can('View:JournalVoucher');
    }

    public function create(AuthUser $authUser): bool
    {
        return $authUser->can('Create:JournalVoucher');
    }

    public function update(AuthUser $authUser, JournalVoucher $journalVoucher): bool
    {
        return $journalVoucher->isDraft() && $authUser->can('Update:JournalVoucher');
    }

    public function delete(AuthUser $authUser, JournalVoucher $journalVoucher): bool
    {
        return $journalVoucher->isDraft() && $authUser->can('Delete:JournalVoucher');
    }

    public function restore(AuthUser $authUser, JournalVoucher $journalVoucher): bool
    {
        return $authUser->can('Restore:JournalVoucher');
    }

    public function forceDelete(AuthUser $authUser, JournalVoucher $journalVoucher): bool
    {
        return $authUser->can('ForceDelete:JournalVoucher');
    }

    public function forceDeleteAny(AuthUser $authUser): bool
    {
        return $authUser->can('ForceDeleteAny:JournalVoucher');
    }

    public function restoreAny(AuthUser $authUser): bool
    {
        return $authUser->can('RestoreAny:JournalVoucher');
    }

    public function replicate(AuthUser $authUser, JournalVoucher $journalVoucher): bool
    {
        return $authUser->can('Replicate:JournalVoucher');
    }

    public function reorder(AuthUser $authUser): bool
    {
        return $authUser->can('Reorder:JournalVoucher');
    }

    public function approve(AuthUser $authUser, JournalVoucher $journalVoucher): bool
    {
        return $authUser->can('Approve:JournalVoucher');
    }

    public function post(AuthUser $authUser, JournalVoucher $journalVoucher): bool
    {
        return $authUser->can('Post:JournalVoucher');
    }

    public function reverse(AuthUser $authUser, JournalVoucher $journalVoucher): bool
    {
        return $authUser->can('Reverse:JournalVoucher');
    }
}
