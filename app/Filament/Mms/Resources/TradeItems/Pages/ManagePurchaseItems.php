<?php

namespace App\Filament\Mms\Resources\TradeItems\Pages;

use App\Filament\Mms\Resources\TradeItems\PurchaseItemResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManagePurchaseItems extends ManageRecords
{
    protected static string $resource = PurchaseItemResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->mutateDataUsing(fn (array $data): array => [...$data, 'is_sale' => false])];
    }
}
