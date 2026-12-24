<?php

namespace App\Filament\Mms\Resources\LedgerAccounts\Tables;

use App\Enums\LedgerAccountType;
use App\Filament\Mms\Pages\Accounting\GeneralLedger;
use App\Models\LedgerAccount;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Support\Enums\FontWeight;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class LedgerAccountsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with('parent')->withExists(['lines', 'children']))
            ->columns([
                TextColumn::make('code')
                    ->label(__('Code'))
                    ->searchable()
                    ->sortable(),
                TextColumn::make('name')
                    ->label(__('Account'))
                    ->state(fn (LedgerAccount $record): string => $record->displayName())
                    ->weight(fn (LedgerAccount $record): ?FontWeight => $record->is_group ? FontWeight::Bold : null)
                    ->searchable(['name', 'name_ar']),
                TextColumn::make('parent.name')->toggledHiddenOnPhone()
                    ->label(__('Under'))
                    ->state(fn (LedgerAccount $record): ?string => $record->parent?->displayName())
                    ->placeholder('—'),
                TextColumn::make('type')
                    ->label(__('Type'))
                    ->badge(),
                TextColumn::make('currency')->toggledHiddenOnPhone()
                    ->label(__('Currency'))
                    ->state(fn (LedgerAccount $record): ?string => $record->holds_money ? $record->currencyCode() : null)
                    ->placeholder('—'),
                IconColumn::make('needs_party')->toggledHiddenOnPhone()
                    ->label(__('Needs a party'))
                    ->boolean(),
                IconColumn::make('is_active')->toggledHiddenOnPhone()
                    ->label(__('Active'))
                    ->boolean(),
            ])
            ->defaultSort('code')
            ->paginated([50, 100, 'all'])
            ->defaultPaginationPageOption(100)
            ->filters([
                SelectFilter::make('type')
                    ->label(__('Type'))
                    ->options(LedgerAccountType::class),
                TernaryFilter::make('is_active')
                    ->label(__('Active')),
            ])
            ->recordActions([
                Action::make('ledger')
                    ->label(__('General ledger'))
                    ->icon('heroicon-o-book-open')
                    ->color('gray')
                    ->iconButton()
                    ->visible(fn (): bool => GeneralLedger::canAccess())
                    ->url(fn (LedgerAccount $record): string => GeneralLedger::getUrl(['account' => $record->getKey()])),
                EditAction::make()->iconButton(),
                DeleteAction::make()
                    ->iconButton()
                    ->hidden(fn (LedgerAccount $record): bool => $record->system_key !== null || $record->lines_exists || $record->children_exists),
            ]);
    }
}
