<?php

namespace App\Filament\Pms\Resources\Quotations\Tables;

use App\Enums\PMS\QuotationStatus;
use App\Models\Quotation;
use Filament\Actions\CreateAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

class QuotationsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with('party'))
            ->columns([
                TextColumn::make('party.name')
                    ->label(__('Prospect / Tenant'))
                    ->searchable()
                    ->sortable(),
                TextColumn::make('base_rent')->toggledHiddenOnPhone()
                    ->label(__('Base Rent'))
                    ->aed(),
                TextColumn::make('vat_amount')->toggledHiddenOnPhone()
                    ->label(__('VAT'))
                    ->aed(),
                TextColumn::make('total_amount')
                    ->label(__('Total'))
                    ->aed()
                    ->weight('bold'),
                TextColumn::make('validity_date')->toggledHiddenOnPhone()
                    ->label(__('Valid Until'))
                    ->date()
                    ->sortable(),
                TextColumn::make('status')
                    ->label(__('Status'))
                    ->badge(),
            ])
            ->defaultSort('created_at', 'desc')
            ->filters([
                SelectFilter::make('status')
                    ->label(__('Status'))
                    ->options(QuotationStatus::class),
            ])
            ->recordActions([
                ViewAction::make(),
                EditAction::make()
                    ->visible(fn (Quotation $record): bool => $record->isEditable()),
            ])
            ->emptyStateHeading(__('No quotations yet'))
            ->emptyStateActions([
                CreateAction::make(),
            ]);
    }
}
