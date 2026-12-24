<?php

namespace App\Filament\Mms\Resources\JournalVouchers\Pages;

use App\Filament\Mms\Resources\JournalVouchers\JournalVoucherResource;
use App\Filament\Support\BookActions;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListJournalVouchers extends ListRecords
{
    protected static string $resource = JournalVoucherResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make(), BookActions::transfer()];
    }
}
