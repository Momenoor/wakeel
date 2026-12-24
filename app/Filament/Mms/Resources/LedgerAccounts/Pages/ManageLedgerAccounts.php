<?php

namespace App\Filament\Mms\Resources\LedgerAccounts\Pages;

use App\Filament\Mms\Resources\LedgerAccounts\LedgerAccountResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageLedgerAccounts extends ManageRecords
{
    protected static string $resource = LedgerAccountResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}
