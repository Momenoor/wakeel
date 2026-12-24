<?php

namespace App\Filament\Mms\Pages\Accounting;

use App\Filament\Mms\Clusters\Accounting\Purchases;
use App\Filament\Mms\Concerns\ListsTradingParties;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Tables\Contracts\HasTable;

/** Accounting → Suppliers. */
class Suppliers extends Page implements HasTable
{
    use ListsTradingParties;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-truck';

    protected static ?string $cluster = Purchases::class;

    protected static ?int $navigationSort = 3;

    protected static function sale(): bool
    {
        return false;
    }
}
