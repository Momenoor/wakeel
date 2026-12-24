<?php

namespace App\Filament\Mms\Resources\MoneyEntries\Pages;

use App\Services\Accounting\MoneyEntries;
use Filament\Actions\DeleteAction;
use Filament\Actions\ViewAction;
use Filament\Resources\Pages\EditRecord;

/** A draft only (MoneyEntryResource::canEdit()). */
abstract class EditMoneyEntry extends EditRecord
{
    protected function getHeaderActions(): array
    {
        return [ViewAction::make(), DeleteAction::make()];
    }

    protected function afterSave(): void
    {
        app(MoneyEntries::class)->total($this->getRecord());
    }

    protected function getRedirectUrl(): string
    {
        return static::getResource()::getUrl('view', ['record' => $this->getRecord()]);
    }
}
