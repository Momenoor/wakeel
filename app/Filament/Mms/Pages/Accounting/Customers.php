<?php

namespace App\Filament\Mms\Pages\Accounting;

use App\Filament\Mms\Concerns\ListsTradingParties;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Tables\Contracts\HasTable;

/** Accounting → Customers. */
class Customers extends Page implements HasTable
{
    use ListsTradingParties;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-users';

    // Under the invoices and receipts.
    protected static ?int $navigationSort = 2;

    protected static function sale(): bool
    {
        return true;
    }
}
