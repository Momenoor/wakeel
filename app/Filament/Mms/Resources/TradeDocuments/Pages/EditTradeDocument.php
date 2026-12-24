<?php

namespace App\Filament\Mms\Resources\TradeDocuments\Pages;

use App\Services\Accounting\TradeDocuments;
use Filament\Actions\DeleteAction;
use Filament\Actions\ViewAction;
use Filament\Resources\Pages\EditRecord;

/** A draft only (TradeDocumentResource::canEdit()). */
abstract class EditTradeDocument extends EditRecord
{
    protected function getHeaderActions(): array
    {
        return [ViewAction::make(), DeleteAction::make()];
    }

    protected function afterSave(): void
    {
        app(TradeDocuments::class)->total($this->getRecord());
    }

    protected function getRedirectUrl(): string
    {
        return static::getResource()::getUrl('view', ['record' => $this->getRecord()]);
    }
}
