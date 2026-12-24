<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/** An invoice, bill, receipt or payment on its way into the books. Only a payment waits for an approval; one cancelled stays, with the voucher that took it back. */
enum BookEntryStatus: string implements HasColor, HasLabel
{
    case DRAFT = 'draft';
    case AWAITING_APPROVAL = 'awaiting_approval';
    case APPROVED = 'approved';
    case POSTED = 'posted';
    case CANCELLED = 'cancelled';

    public function getLabel(): ?string
    {
        return match ($this) {
            self::DRAFT => __('Draft'),
            self::AWAITING_APPROVAL => __('Awaiting approval'),
            self::APPROVED => __('Approved'),
            self::POSTED => __('Posted'),
            self::CANCELLED => __('Cancelled'),
        };
    }

    public function getColor(): string|array|null
    {
        return match ($this) {
            self::DRAFT => 'gray',
            self::AWAITING_APPROVAL => 'warning',
            self::APPROVED => 'info',
            self::POSTED => 'success',
            self::CANCELLED => 'danger',
        };
    }
}
