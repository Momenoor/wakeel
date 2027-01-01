<?php

namespace App\Filament\Mms\Resources\TradeItems\Pages;

use App\Filament\Mms\Resources\TradeItems\SalesItemResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageSalesItems extends ManageRecords
{
    protected static string $resource = SalesItemResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->mutateDataUsing(fn (array $data): array => [...$data, 'is_sale' => true])];
    }
}
