<?php

namespace App\Filament\Mms\Resources\TradeDocuments\Pages;

use App\Filament\Mms\Resources\MoneyEntries\SupplierPaymentResource;
use App\Filament\Mms\Resources\TradeDocuments\SupplierBillResource;
use App\Filament\Support\BookActions;

class ListSupplierBills extends ListTradeDocuments
{
    protected static string $resource = SupplierBillResource::class;

    protected function getHeaderActions(): array
    {
        return [...parent::getHeaderActions(), BookActions::new('new_payment', __('Pay'), 'heroicon-o-banknotes', SupplierPaymentResource::class)];
    }
}
