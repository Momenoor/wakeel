<?php

namespace App\Filament\Mms\Resources\JournalVouchers\Pages;

use App\Enums\JournalVoucherKind;
use App\Filament\Mms\Resources\JournalVouchers\JournalVoucherResource;
use App\Models\Company;
use App\Services\Accounting\Books;
use Filament\Resources\Pages\CreateRecord;

class CreateJournalVoucher extends CreateRecord
{
    protected static string $resource = JournalVoucherResource::class;

    /** Opening balances have a date of their own: the day before the company's books start. */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        if (($data['kind'] ?? null) === JournalVoucherKind::OPENING || ($data['kind'] ?? null) === JournalVoucherKind::OPENING->value) {
            $data['date'] = app(Books::class)->openingDate(Company::findOrFail($data['company_id']))->toDateString();
        }

        return $data;
    }

    protected function getRedirectUrl(): string
    {
        return JournalVoucherResource::getUrl('view', ['record' => $this->getRecord()]);
    }
}
