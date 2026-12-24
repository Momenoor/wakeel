<?php

namespace App\Filament\Mms\Pages\Accounting;

use App\Filament\Mms\Concerns\ListsTradingParties;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Tables\Contracts\HasTable;

/** Accounting → Suppliers. */
class Suppliers extends Page implements HasTable
{
    use ListsTradingParties;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-truck';

    // Under the bills and payments.
    protected static ?int $navigationSort = 4;

    protected static function sale(): bool
    {
        return false;
    }
}
