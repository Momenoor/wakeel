<?php

namespace App\Filament\Mms\Resources\TradeDocuments\Pages;

use App\Enums\TradeDocumentKind;
use App\Services\Accounting\TradeDocuments;
use Filament\Resources\Pages\CreateRecord;

abstract class CreateTradeDocument extends CreateRecord
{
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        return [...$data, 'kind' => static::getResource()::sale() ? TradeDocumentKind::INVOICE : TradeDocumentKind::BILL];
    }

    protected function afterCreate(): void
    {
        app(TradeDocuments::class)->total($this->getRecord());
    }

    protected function getRedirectUrl(): string
    {
        return static::getResource()::getUrl('view', ['record' => $this->getRecord()]);
    }
}
