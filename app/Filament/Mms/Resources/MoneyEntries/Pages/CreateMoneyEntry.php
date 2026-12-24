<?php

namespace App\Filament\Mms\Resources\MoneyEntries\Pages;

use App\Services\Accounting\MoneyEntries;
use Filament\Resources\Pages\CreateRecord;

abstract class CreateMoneyEntry extends CreateRecord
{
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        return [...$data, 'kind' => static::getResource()::kind()];
    }

    protected function afterCreate(): void
    {
        app(MoneyEntries::class)->total($this->getRecord());
    }

    protected function getRedirectUrl(): string
    {
        return static::getResource()::getUrl('view', ['record' => $this->getRecord()]);
    }
}
