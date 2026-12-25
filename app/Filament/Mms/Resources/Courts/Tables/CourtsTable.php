<?php

namespace App\Filament\Mms\Resources\Courts\Tables;

use App\Models\Court;
use App\Services\Accounting\SupplyEmirate;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class CourtsTable
{
    public static function configure(Table $table): Table
    {
        $inUse = fn (): bool => (bool) config('modules.mms_accounting', true);

        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with('party'))
            ->columns([
                TextColumn::make('name')
                    ->label(__('Name'))
                    ->sortable(),
                TextColumn::make('phone')
                    ->label(__('Phone'))
                    ->sortable(),
                TextColumn::make('email')
                    ->label(__('Email address'))
                    ->sortable(),
                TextColumn::make('address')
                    ->label(__('Address'))
                    ->sortable(),
                TextColumn::make('emirate')
                    ->label(__('Emirate'))
                    ->state(fn (Court $record): string => SupplyEmirate::label($record->emirate))
                    ->visible($inUse),
                TextColumn::make('invoiced_to')
                    ->label(__('Its matters are invoiced to'))
                    ->state(fn (Court $record): string => $record->is_invoiced ? ($record->party->name ?? $record->name) : __('The first party'))
                    ->visible($inUse),
            ])
            ->filters([
                //
            ])
            ->recordActions([
                ViewAction::make(),
                EditAction::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ]);
    }
}
