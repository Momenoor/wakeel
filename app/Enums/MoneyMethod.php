<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

enum MoneyMethod: string implements HasLabel
{
    case TRANSFER = 'transfer';
    case CHEQUE = 'cheque';
    case CASH = 'cash';
    case CARD = 'card';

    public function getLabel(): ?string
    {
        return match ($this) {
            self::TRANSFER => __('Bank transfer'),
            self::CHEQUE => __('Cheque'),
            self::CASH => __('Cash'),
            self::CARD => __('Card'),
        };
    }
}
