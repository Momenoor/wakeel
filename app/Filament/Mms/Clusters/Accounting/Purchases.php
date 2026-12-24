<?php

namespace App\Filament\Mms\Clusters\Accounting;

use App\Filament\Mms\Resources\MoneyEntries\SupplierPaymentResource;
use BackedEnum;

/** Accounting → Purchases: bills, payments and suppliers. */
class Purchases extends AccountingCluster
{
    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-shopping-cart';

    protected static ?int $navigationSort = 2;

    protected static ?string $slug = 'accounting/purchases';

    public static function getNavigationLabel(): string
    {
        return __('Purchases');
    }

    /** The payments waiting for the reader's approval. */
    public static function getNavigationBadge(): ?string
    {
        return SupplierPaymentResource::canAccess() ? SupplierPaymentResource::getNavigationBadge() : null;
    }

    public static function getNavigationBadgeColor(): string
    {
        return SupplierPaymentResource::getNavigationBadgeColor();
    }

    public static function getNavigationBadgeTooltip(): ?string
    {
        return SupplierPaymentResource::getNavigationBadgeTooltip();
    }
}
