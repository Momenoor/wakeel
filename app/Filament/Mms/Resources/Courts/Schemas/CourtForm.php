<?php

namespace App\Filament\Mms\Resources\Courts\Schemas;

use App\Filament\Support\BookFields;
use App\Services\Accounting\SupplyEmirate;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;

class CourtForm
{
    public static function configure(Schema $schema): Schema
    {
        $inUse = fn (): bool => (bool) config('modules.mms_accounting', true);

        return $schema
            ->components([
                TextInput::make('name')
                    ->label(__('Name'))
                    ->required(),
                TextInput::make('phone')
                    ->label(__('Phone')),
                TextInput::make('email')
                    ->label(__('Email address')),
                Textarea::make('address')
                    ->label(__('Address')),
                Select::make('emirate')
                    ->label(__('Emirate'))
                    ->options(SupplyEmirate::options())
                    ->placeholder(SupplyEmirate::label(null))
                    ->helperText(__('Where what is invoiced on its matters is on the VAT return.'))
                    ->visible($inUse),
                Toggle::make('is_invoiced')
                    ->label(__('Invoice its matters\' fees to it'))
                    ->helperText(__('A matter of only one party is invoiced to that party all the same. Off: always to the first party.'))
                    ->default(true)
                    ->live()
                    ->visible($inUse),
                BookFields::party(__('The customer it is'), 'customer')
                    ->placeholder(__('A customer of its name'))
                    ->visible(fn (Get $get): bool => $inUse() && $get('is_invoiced')),
            ]);
    }
}
