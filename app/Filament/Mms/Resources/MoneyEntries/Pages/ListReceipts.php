<?php

namespace App\Filament\Mms\Resources\MoneyEntries\Pages;

use App\Enums\LetterTemplateCategories;
use App\Filament\Mms\Resources\MoneyEntries\ReceiptResource;
use App\Filament\Support\BookDesignAction;

class ListReceipts extends ListMoneyEntries
{
    protected static string $resource = ReceiptResource::class;

    protected function getHeaderActions(): array
    {
        return [...parent::getHeaderActions(), BookDesignAction::make(LetterTemplateCategories::RECEIPT)];
    }
}
