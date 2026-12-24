<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/** Where what moves on an account is on the cash flow statement. */
enum CashFlowClass: string implements HasLabel
{
    case OPERATING = 'operating';
    case INVESTING = 'investing';
    case FINANCING = 'financing';

    public function getLabel(): string
    {
        return match ($this) {
            self::OPERATING => __('Operating activities'),
            self::INVESTING => __('Investing activities'),
            self::FINANCING => __('Financing activities'),
        };
    }
}
