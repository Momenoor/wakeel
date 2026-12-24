<?php

namespace App\Filament\Mms\Resources\TradeDocuments;

use App\Filament\Mms\Clusters\Accounting\Sales;
use App\Filament\Mms\Resources\TradeDocuments\Pages\CreateTaxInvoice;
use App\Filament\Mms\Resources\TradeDocuments\Pages\EditTaxInvoice;
use App\Filament\Mms\Resources\TradeDocuments\Pages\ListTaxInvoices;
use App\Filament\Mms\Resources\TradeDocuments\Pages\ViewTaxInvoice;
use BackedEnum;

/** Accounting → Tax invoices: the office's invoices and credit notes. */
class TaxInvoiceResource extends TradeDocumentResource
{
    protected static string|null|BackedEnum $navigationIcon = 'heroicon-o-document-currency-dollar';

    protected static ?string $cluster = Sales::class;

    protected static ?int $navigationSort = 1;

    protected static ?string $slug = 'tax-invoices';

    public static function sale(): bool
    {
        return true;
    }

    public static function getModelLabel(): string
    {
        return __('Tax invoice');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Tax invoices');
    }

    public static function getPages(): array
    {
        return [
            'index' => ListTaxInvoices::route('/'),
            'create' => CreateTaxInvoice::route('/create'),
            'view' => ViewTaxInvoice::route('/{record}'),
            'edit' => EditTaxInvoice::route('/{record}/edit'),
        ];
    }
}
