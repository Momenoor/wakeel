<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/** Why a tax credit note is issued: article 61(1) of the VAT law, by the codes of an electronic one. */
enum CreditReason: string implements HasLabel
{
    case CANCELLED = 'DL8.61.1.A';
    case TREATMENT_CHANGED = 'DL8.61.1.B';
    case AMOUNT_CHANGED = 'DL8.61.1.C';
    case RETURNED = 'DL8.61.1.D';
    case ERROR = 'DL8.61.1.E';

    public function getLabel(): string
    {
        return match ($this) {
            self::CANCELLED => __('The work was cancelled'),
            self::TREATMENT_CHANGED => __('Its VAT treatment changed, as the work itself changed'),
            self::AMOUNT_CHANGED => __('The agreed amount changed'),
            self::RETURNED => __('It was returned, and its price given back'),
            self::ERROR => __('VAT was charged by mistake'),
        };
    }
}
