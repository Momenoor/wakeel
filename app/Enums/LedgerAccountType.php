<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/** What an account of the chart is — which statement it is on, and the side it grows on. */
enum LedgerAccountType: string implements HasColor, HasLabel
{
    case ASSET = 'asset';
    case LIABILITY = 'liability';
    case EQUITY = 'equity';
    case INCOME = 'income';
    case EXPENSE = 'expense';

    public function getLabel(): ?string
    {
        return match ($this) {
            self::ASSET => __('Asset'),
            self::LIABILITY => __('Liability'),
            self::EQUITY => __('Equity'),
            self::INCOME => __('Income'),
            self::EXPENSE => __('Expense'),
        };
    }

    public function getColor(): string|array|null
    {
        return match ($this) {
            self::ASSET => 'info',
            self::LIABILITY => 'warning',
            self::EQUITY => 'primary',
            self::INCOME => 'success',
            self::EXPENSE => 'danger',
        };
    }
}
