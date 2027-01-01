<?php

namespace App\Filament\Mms\Resources\TradeItems;

use App\Filament\Mms\Clusters\Accounting\Sales;
use App\Filament\Mms\Resources\TradeItems\Pages\ManageSalesItems;
use BackedEnum;

/** Accounting → Sales → Sales items: what the office invoices. */
class SalesItemResource extends TradeItemResource
{
    protected static string|null|BackedEnum $navigationIcon = 'heroicon-o-tag';

    protected static ?string $cluster = Sales::class;

    protected static ?int $navigationSort = 6;

    protected static ?string $slug = 'sales-items';

    public static function sale(): bool
    {
        return true;
    }

    public static function getModelLabel(): string
    {
        return __('Sales item');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Sales items');
    }

    public static function getPages(): array
    {
        return ['index' => ManageSalesItems::route('/')];
    }
}
