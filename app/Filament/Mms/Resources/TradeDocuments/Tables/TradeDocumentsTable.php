<?php

namespace App\Filament\Mms\Resources\TradeDocuments\Tables;

use App\Enums\BookEntryStatus;
use App\Enums\FeeStatus;
use App\Enums\TradeDocumentKind;
use App\Filament\Mms\Resources\TradeDocuments\SupplierBillResource;
use App\Filament\Mms\Resources\TradeDocuments\TaxInvoiceResource;
use App\Filament\Support\BookActions;
use App\Models\Company;
use App\Models\TradeDocument;
use App\Services\Accounting\ExchangeRates;
use App\Support\Currency;
use App\Support\MatterSearch;
use App\Support\ReportDateRangeFilter;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class TradeDocumentsTable
{
    public static function configure(Table $table, bool $sale): Table
    {
        $resource = $sale ? TaxInvoiceResource::class : SupplierBillResource::class;

        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['company', 'party', 'matter']))
            ->columns([
                TextColumn::make('number')
                    ->label(__('Number'))
                    ->state(fn (TradeDocument $record): string => $record->displayNumber())
                    ->description(fn (TradeDocument $record): ?string => match (true) {
                        $record->is_opening => __('Owed before the books started'),
                        $record->kind->reduces() => $record->kind->getLabel(),
                        default => null,
                    })
                    ->searchable(),
                TextColumn::make('date')
                    ->label(__('Date'))
                    ->date()
                    ->sortable(),
                TextColumn::make('party.name')
                    ->label($sale ? __('Customer') : __('Supplier'))
                    ->searchable()
                    ->wrap(),
                TextColumn::make('matter_id')->toggledHiddenOnPhone()
                    ->label(__('Matter'))
                    ->state(fn (TradeDocument $record): ?string => $record->matter ? MatterSearch::label($record->matter, short: true) : null)
                    ->placeholder('—'),
                TextColumn::make('company.name')->toggledHiddenOnPhone()
                    ->label(__('Company'))
                    ->state(fn (TradeDocument $record): string => $record->company->displayName())
                    ->toggleable(isToggledHiddenByDefault: count(Company::withBooks()) < 2),
                TextColumn::make('due_date')->toggledHiddenOnPhone()
                    ->label(__('Due date'))
                    ->date()
                    ->placeholder('—')
                    ->color(fn (TradeDocument $record): ?string => $record->due_date?->isPast() && self::open($record) > 0 ? 'danger' : null)
                    ->sortable(),
                TextColumn::make('total')
                    ->label(__('Total'))
                    // A note takes off.
                    ->state(fn (TradeDocument $record): float => (float) $record->total * ($record->kind->reduces() ? -1 : 1))
                    ->formatStateUsing(fn (TradeDocument $record, $state) => Currency::of($state, $record->currency))
                    ->description(fn (TradeDocument $record) => $record->isForeign() ? Currency::format((float) $record->base_total * ($record->kind->reduces() ? -1 : 1)) : null)
                    ->alignEnd()
                    ->sortable(),
                TextColumn::make('open')
                    ->label(__('Still owed'))
                    ->state(fn (TradeDocument $record): ?float => self::open($record))
                    ->formatStateUsing(fn (TradeDocument $record, $state) => Currency::of($state, $record->currency))
                    ->description(fn (TradeDocument $record) => $record->isForeign() && self::open($record) !== null ? Currency::format((float) $record->open_in_dirhams) : null)
                    ->placeholder('—')
                    ->alignEnd(),
                TextColumn::make('payment')
                    ->toggledHiddenOnPhone()
                    ->label(__('Payment Status'))
                    ->state(fn (TradeDocument $record): ?FeeStatus => $record->payment())
                    ->badge()
                    ->placeholder('—'),
                TextColumn::make('status')
                    ->label(__('Status'))
                    ->badge(),
            ])
            ->defaultSort(fn (Builder $query): Builder => $query->orderByDesc('trade_documents.date')->orderByDesc('trade_documents.id'))
            ->filters([
                Filter::make('owed')
                    ->label(__('Still owed'))
                    ->query(fn (Builder $query): Builder => $query->outstanding($sale ? TradeDocumentKind::INVOICE : TradeDocumentKind::BILL)),
                SelectFilter::make('status')
                    ->label(__('Status'))
                    ->options(collect(BookEntryStatus::cases())
                        ->reject(fn (BookEntryStatus $status): bool => in_array($status, [BookEntryStatus::AWAITING_APPROVAL, BookEntryStatus::APPROVED], true) || ($sale && $status === BookEntryStatus::CANCELLED))
                        ->mapWithKeys(fn (BookEntryStatus $status): array => [$status->value => (string) $status->getLabel()])->all()),
                SelectFilter::make('kind')
                    ->label(__('Kind'))
                    ->options(collect(TradeDocumentKind::ofSide($sale))->mapWithKeys(fn (TradeDocumentKind $kind): array => [$kind->value => (string) $kind->getLabel()])->all()),
                SelectFilter::make('company_id')
                    ->label(__('Company'))
                    ->options(fn (): array => Company::withBooks()),
                SelectFilter::make('currency')
                    ->label(__('Currency'))
                    ->options(Currency::options())
                    ->visible(fn (): bool => ExchangeRates::inUse()),
                ReportDateRangeFilter::make(column: 'trade_documents.date', label: __('Period'), name: 'period'),
            ])
            ->recordActions([
                ViewAction::make()->iconButton(),
                EditAction::make()->iconButton()->visible(fn (TradeDocument $record): bool => $record->isDraft()),
                ActionGroup::make([
                    BookActions::step('issue', $sale ? __('Issue') : __('Post'), 'heroicon-o-book-open', $resource, 'post', fn (TradeDocument $record): bool => $record->isDraft() && auth()->user()->can('post', $record)),
                    BookActions::step('settle', $sale ? __('Record a receipt') : __('Pay'), 'heroicon-o-banknotes', $resource, 'settle', fn (TradeDocument $record): bool => (float) self::open($record) > 0
                        && auth()->user()->can('Create:MoneyEntry') && (! $sale || auth()->user()->can('Post:MoneyEntry'))),
                    BookActions::step('credit', $sale ? __('Credit note') : __('Supplier credit note'), 'heroicon-o-receipt-refund', $resource, 'credit', fn (TradeDocument $record): bool => $record->isPosted() && ! $record->kind->reduces()
                        && auth()->user()->can('Create:TradeDocument')),
                    Action::make('print')
                        ->label(__('Print'))
                        ->icon('heroicon-o-printer')
                        ->visible(fn (TradeDocument $record): bool => $sale && ! $record->is_opening)
                        ->url(fn (TradeDocument $record): string => route('accounting.tax-invoice.print', $record))
                        ->openUrlInNewTab(),
                    DeleteAction::make()->visible(fn (TradeDocument $record): bool => $record->isDraft()),
                ]),
            ])
            ->emptyStateHeading($sale ? __('No tax invoices yet') : __('No supplier bills yet'));
    }

    /** What is still owed on it; nothing to say of a draft or a note. */
    private static function open(TradeDocument $document): ?float
    {
        return $document->isPosted() && ! $document->kind->reduces() ? (float) $document->open : null;
    }
}
