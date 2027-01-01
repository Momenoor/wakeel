<?php

namespace App\Filament\Mms\Resources\TradeItems;

use App\Filament\Mms\Clusters\Accounting\Purchases;
use App\Filament\Mms\Resources\TradeItems\Pages\ManagePurchaseItems;
use BackedEnum;

/** Accounting → Purchases → Purchase items: what suppliers bill it for. */
class PurchaseItemResource extends TradeItemResource
{
    protected static string|null|BackedEnum $navigationIcon = 'heroicon-o-tag';

    protected static ?string $cluster = Purchases::class;

    protected static ?int $navigationSort = 5;

    protected static ?string $slug = 'purchase-items';

    public static function sale(): bool
    {
        return false;
    }

    public static function getModelLabel(): string
    {
        return __('Purchase item');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Purchase items');
    }

    public static function getPages(): array
    {
        return ['index' => ManagePurchaseItems::route('/')];
    }
}
