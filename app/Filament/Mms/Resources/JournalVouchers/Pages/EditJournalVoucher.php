<?php

namespace App\Filament\Mms\Resources\JournalVouchers\Pages;

use App\Filament\Mms\Resources\JournalVouchers\JournalVoucherResource;
use Filament\Actions\DeleteAction;
use Filament\Actions\ViewAction;
use Filament\Resources\Pages\EditRecord;

/** A draft only (JournalVoucherPolicy::update()). */
class EditJournalVoucher extends EditRecord
{
    protected static string $resource = JournalVoucherResource::class;

    protected function getHeaderActions(): array
    {
        return [ViewAction::make(), DeleteAction::make()];
    }

    protected function getRedirectUrl(): string
    {
        return JournalVoucherResource::getUrl('view', ['record' => $this->getRecord()]);
    }
}
