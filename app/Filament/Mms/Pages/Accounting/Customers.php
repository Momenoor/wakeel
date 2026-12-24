<?php

namespace App\Filament\Mms\Pages\Accounting;

use App\Filament\Mms\Clusters\Accounting\Sales;
use App\Filament\Mms\Concerns\ListsTradingParties;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Tables\Contracts\HasTable;

/** Accounting → Customers. */
class Customers extends Page implements HasTable
{
    use ListsTradingParties;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-users';

    protected static ?string $cluster = Sales::class;

    protected static ?int $navigationSort = 3;

    protected static function sale(): bool
    {
        return true;
    }
}
