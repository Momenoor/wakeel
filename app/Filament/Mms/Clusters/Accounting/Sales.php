<?php

namespace App\Filament\Mms\Clusters\Accounting;

use BackedEnum;

/** Accounting → Sales: invoices, receipts, customers, and the matters' fees. */
class Sales extends AccountingCluster
{
    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-document-currency-dollar';

    protected static ?int $navigationSort = 1;

    protected static ?string $slug = 'accounting/sales';

    public static function getNavigationLabel(): string
    {
        return __('Sales');
    }
}
