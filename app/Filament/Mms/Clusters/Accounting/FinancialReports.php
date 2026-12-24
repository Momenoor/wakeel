<?php

namespace App\Filament\Mms\Clusters\Accounting;

use BackedEnum;

/** Accounting → Reports and VAT. */
class FinancialReports extends AccountingCluster
{
    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-chart-bar';

    protected static ?int $navigationSort = 5;

    protected static ?string $slug = 'accounting/reports';

    public static function getNavigationLabel(): string
    {
        return __('Reports and VAT');
    }
}
