<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/**
 * The way of a voucher into the books: prepared, approved by a manager, posted by the accountant. Only a draft can
 * be changed; only a posted one is in the ledger, and it stays there — taken back by a reversal, never deleted.
 */
enum JournalVoucherStatus: string implements HasColor, HasLabel
{
    case DRAFT = 'draft';
    case AWAITING_APPROVAL = 'awaiting_approval';
    case APPROVED = 'approved';
    case POSTED = 'posted';

    public function getLabel(): ?string
    {
        return match ($this) {
            self::DRAFT => __('Draft'),
            self::AWAITING_APPROVAL => __('Awaiting approval'),
            self::APPROVED => __('Approved'),
            self::POSTED => __('Posted'),
        };
    }

    public function getColor(): string|array|null
    {
        return match ($this) {
            self::DRAFT => 'gray',
            self::AWAITING_APPROVAL => 'warning',
            self::APPROVED => 'info',
            self::POSTED => 'success',
        };
    }
}
