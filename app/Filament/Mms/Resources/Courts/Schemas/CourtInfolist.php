<?php

namespace App\Filament\Mms\Resources\Courts\Schemas;

use App\Models\Court;
use App\Services\Accounting\SupplyEmirate;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Schema;

class CourtInfolist
{
    public static function configure(Schema $schema): Schema
    {
        $inUse = fn (): bool => (bool) config('modules.mms_accounting', true);

        return $schema
            ->components([
                TextEntry::make('name')->label(__('Name')),
                TextEntry::make('phone')->label(__('Phone')),
                TextEntry::make('email')->label(__('Email address')),
                TextEntry::make('address')->label(__('Address')),
                TextEntry::make('emirate')->label(__('Emirate'))
                    ->state(fn (Court $record): string => SupplyEmirate::label($record->emirate))
                    ->visible($inUse),
                TextEntry::make('invoiced_to')->label(__('Its matters are invoiced to'))
                    ->state(fn (Court $record): string => $record->is_invoiced ? ($record->party->name ?? $record->name) : __('The first party'))
                    ->visible($inUse),
                TextEntry::make('created_at')->label(__('Created'))->dateTime(),
                TextEntry::make('updated_at')->label(__('Updated'))->dateTime(),
            ]);
    }
}
