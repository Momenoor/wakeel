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

    public function getLabel(): ?string
    {
        return match ($this) {
            self::MANUAL => __('Journal voucher'),
            self::OPENING => __('Opening balances'),
            self::REVERSAL => __('Reversal'),
        };
    }
}
