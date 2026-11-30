<?php

namespace App\Filament\Pms\Resources\OwnerGroups\Tables;

use App\Filament\Pms\Actions\KeepsHistory;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class OwnerGroupsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->withCount(['ownerProfiles', 'bankAccounts', 'properties']))
            ->columns([
                TextColumn::make('name')
                    ->label(__('Group Name'))
                    ->searchable()
                    ->sortable(),
                TextColumn::make('owner_profiles_count')->visibleFrom('md')
                    ->label(__('Members')),
                TextColumn::make('trn')->visibleFrom('md')
                    ->label(__('TRN'))
                    ->placeholder('—'),
                TextColumn::make('bank_accounts_count')->visibleFrom('md')
                    ->label(__('Bank Accounts')),
                TextColumn::make('properties_count')
                    ->label(__('Properties')),
            ])
            ->defaultSort('name')
            ->recordActions([
                EditAction::make()->iconButton(),
                DeleteAction::make()->iconButton()->before(KeepsHistory::guard()),
            ])
            ->emptyStateHeading(__('No owner groups yet'))
            ->emptyStateActions([
                CreateAction::make(),
            ]);
    }
}
