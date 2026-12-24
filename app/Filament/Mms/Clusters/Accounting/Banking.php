<?php

namespace App\Filament\Mms\Clusters\Accounting;

use BackedEnum;

/** Accounting → Bank and cash: statements, transfers and exchange rates. */
class Banking extends AccountingCluster
{
    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-building-library';

    protected static ?int $navigationSort = 3;

    protected static ?string $slug = 'accounting/banking';

    public static function getNavigationLabel(): string
    {
        return __('Bank and cash');
    }
}
