<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

enum JournalVoucherKind: string implements HasLabel
{
    case MANUAL = 'manual';

    /** A company's balances the day before its books start. */
    case OPENING = 'opening';

    /** A posted voucher taken back: its debits and credits changed over. */
    case REVERSAL = 'reversal';

    // Written by the invoice, bill, receipt, payment or VAT return it is about, and taken back only through it.
    case INVOICE = 'invoice';
    case CREDIT_NOTE = 'credit_note';
    case BILL = 'bill';
    case SUPPLIER_CREDIT = 'supplier_credit';
    case RECEIPT = 'receipt';
    case PAYMENT = 'payment';
    case VAT_RETURN = 'vat_return';

    public function getLabel(): ?string
    {
        return match ($this) {
            self::MANUAL => __('Journal voucher'),
            self::OPENING => __('Opening balances'),
            self::REVERSAL => __('Reversal'),
            self::INVOICE => __('Tax invoice'),
            self::CREDIT_NOTE => __('Tax credit note'),
            self::BILL => __('Supplier bill'),
            self::SUPPLIER_CREDIT => __('Supplier credit note'),
            self::RECEIPT => __('Receipt voucher'),
            self::PAYMENT => __('Payment voucher'),
            self::VAT_RETURN => __('VAT return'),
        };
    }
}
