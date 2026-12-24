<?php

namespace App\Filament\Mms\Clusters\Accounting;

use BackedEnum;

/** Accounting → Books: vouchers, the ledger, its accounts, fixed assets and the closing of months. */
class Ledger extends AccountingCluster
{
    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-book-open';

    protected static ?int $navigationSort = 4;

    protected static ?string $slug = 'accounting/books';

    public static function getNavigationLabel(): string
    {
        return __('Books');
    }
}
