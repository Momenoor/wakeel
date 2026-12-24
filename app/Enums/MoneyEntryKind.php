<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

enum MoneyEntryKind: string implements HasLabel
{
    case RECEIPT = 'receipt';
    case PAYMENT = 'payment';

    public function getLabel(): ?string
    {
        return match ($this) {
            self::RECEIPT => __('Receipt voucher'),
            self::PAYMENT => __('Payment voucher'),
        };
    }

    public function prefix(): string
    {
        return $this === self::RECEIPT ? 'RV' : 'PV';
    }

    public function voucherKind(): JournalVoucherKind
    {
        return JournalVoucherKind::from($this->value);
    }

    /** What it settles: customers' invoices, or suppliers' bills. */
    public function settles(): TradeDocumentKind
    {
        return $this === self::RECEIPT ? TradeDocumentKind::INVOICE : TradeDocumentKind::BILL;
    }
}
