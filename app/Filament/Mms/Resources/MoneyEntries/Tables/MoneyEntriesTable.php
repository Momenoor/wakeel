<?php

namespace App\Filament\Mms\Resources\MoneyEntries\Tables;

use App\Enums\BookEntryStatus;
use App\Enums\MoneyEntryKind;
use App\Filament\Mms\Resources\MoneyEntries\ReceiptResource;
use App\Filament\Mms\Resources\MoneyEntries\SupplierPaymentResource;
use App\Filament\Support\BookActions;
use App\Models\Company;
use App\Models\LedgerAccount;
use App\Models\MoneyEntry;
use App\Support\Currency;
use App\Support\MatterSearch;
use App\Support\ReportDateRangeFilter;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class MoneyEntriesTable
{
    public static function configure(Table $table, MoneyEntryKind $kind): Table
    {
        $receipt = $kind === MoneyEntryKind::RECEIPT;
        $resource = $receipt ? ReceiptResource::class : SupplierPaymentResource::class;

        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['company', 'party', 'matter', 'account', 'voucher']))
            ->columns([
                TextColumn::make('sequence')
                    ->label(__('Number'))
                    ->state(fn (MoneyEntry $record): string => $record->displayNumber()),
                TextColumn::make('date')->label(__('Date'))->date()->sortable(),
                TextColumn::make('party.name')
                    ->label($receipt ? __('Received from') : __('Paid to'))
                    ->placeholder('—')
                    ->searchable()
                    ->wrap(),
                TextColumn::make('description')->toggledHiddenOnPhone()
                    ->label(__('Description'))
                    ->description(fn (MoneyEntry $record): ?string => $record->reference)
                    ->searchable(['description', 'reference'])
                    ->limit(60)
                    ->wrap(),
                TextColumn::make('matter_id')->toggledHiddenOnPhone()
                    ->label(__('Matter'))
                    ->state(fn (MoneyEntry $record): ?string => $record->matter ? MatterSearch::label($record->matter, short: true) : null)
                    ->placeholder('—'),
                TextColumn::make('ledger_account_id')->toggledHiddenOnPhone()
                    ->label(__('Bank or cash account'))
                    ->state(fn (MoneyEntry $record): ?string => $record->account?->displayName())
                    ->placeholder('—'),
                TextColumn::make('amount')->label(__('Amount'))->alignEnd()->sortable()
                    ->formatStateUsing(fn (MoneyEntry $record, $state) => Currency::of($state, $record->currency))
                    ->description(fn (MoneyEntry $record) => $record->isForeign() ? Currency::format($record->base_amount) : null),
                TextColumn::make('status')->label(__('Status'))->badge(),
            ])
            ->defaultSort(fn (Builder $query): Builder => $query->orderByDesc('date')->orderByDesc('id'))
            ->filters([
                SelectFilter::make('status')
                    ->label(__('Status'))
                    ->options($receipt
                        ? collect([BookEntryStatus::DRAFT, BookEntryStatus::POSTED, BookEntryStatus::CANCELLED])->mapWithKeys(fn (BookEntryStatus $status): array => [$status->value => (string) $status->getLabel()])->all()
                        : BookEntryStatus::class),
                SelectFilter::make('ledger_account_id')
                    ->label(__('Bank or cash account'))
                    ->options(fn (): array => LedgerAccount::options(LedgerAccount::query()->holdingMoney())),
                SelectFilter::make('company_id')
                    ->label(__('Company'))
                    ->options(fn (): array => Company::withBooks()),
                ReportDateRangeFilter::make(column: 'money_entries.date', label: __('Period'), name: 'period'),
            ])
            ->recordActions([
                ViewAction::make()->iconButton(),
                EditAction::make()->iconButton()->visible(fn (MoneyEntry $record): bool => $record->isDraft()),
                ActionGroup::make([
                    BookActions::step('approve', __('Approve'), 'heroicon-o-check-badge', $resource, 'approve', fn (MoneyEntry $record): bool => $record->status === BookEntryStatus::AWAITING_APPROVAL && auth()->user()->can('approve', $record)),
                    BookActions::step('post', __('Post'), 'heroicon-o-book-open', $resource, 'post', fn (MoneyEntry $record): bool => $record->status === ($receipt ? BookEntryStatus::DRAFT : BookEntryStatus::APPROVED) && auth()->user()->can('post', $record)),
                    Action::make('print')
                        ->label(__('Print'))
                        ->icon('heroicon-o-printer')
                        // A receipt as it is given to who paid; a payment, its voucher.
                        ->visible(fn (MoneyEntry $record): bool => $receipt || ($record->voucher !== null && auth()->user()->can('view', $record->voucher)))
                        ->url(fn (MoneyEntry $record): string => $receipt
                            ? route('accounting.receipt.print', $record)
                            : route('accounting.journal-voucher.print', ['voucher' => $record->journal_voucher_id]))
                        ->openUrlInNewTab(),
                    DeleteAction::make()->visible(fn (MoneyEntry $record): bool => $record->isDraft()),
                ]),
            ])
            ->emptyStateHeading($receipt ? __('No receipts yet') : __('No payments yet'));
    }
}
