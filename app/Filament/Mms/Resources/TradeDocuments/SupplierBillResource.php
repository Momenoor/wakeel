<?php

namespace App\Filament\Mms\Resources\TradeDocuments;

use App\Filament\Mms\Clusters\Accounting\Purchases;
use App\Filament\Mms\Resources\TradeDocuments\Pages\CreateSupplierBill;
use App\Filament\Mms\Resources\TradeDocuments\Pages\EditSupplierBill;
use App\Filament\Mms\Resources\TradeDocuments\Pages\ListSupplierBills;
use App\Filament\Mms\Resources\TradeDocuments\Pages\ViewSupplierBill;
use BackedEnum;

/** Accounting → Supplier bills: what suppliers billed the office, and their credit notes. */
class SupplierBillResource extends TradeDocumentResource
{
    protected static string|null|BackedEnum $navigationIcon = 'heroicon-o-receipt-percent';

    protected static ?string $cluster = Purchases::class;

    protected static ?int $navigationSort = 1;

    protected static ?string $slug = 'supplier-bills';

    public static function sale(): bool
    {
        return false;
    }

    public static function getModelLabel(): string
    {
        return __('Supplier bill');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Supplier bills');
    }

    public static function getPages(): array
    {
        return [
            'index' => ListSupplierBills::route('/'),
            'create' => CreateSupplierBill::route('/create'),
            'view' => ViewSupplierBill::route('/{record}'),
            'edit' => EditSupplierBill::route('/{record}/edit'),
        ];
    }
}
