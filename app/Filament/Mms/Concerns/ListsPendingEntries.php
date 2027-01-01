<?php

namespace App\Filament\Mms\Concerns;

use App\Enums\MoneyEntryKind;
use App\Enums\TradeDocumentKind;
use App\Filament\Mms\Resources\JournalVouchers\JournalVoucherResource;
use App\Filament\Mms\Resources\MoneyEntries\ReceiptResource;
use App\Filament\Mms\Resources\MoneyEntries\SupplierPaymentResource;
use App\Filament\Mms\Resources\TradeDocuments\SupplierBillResource;
use App\Filament\Mms\Resources\TradeDocuments\TaxInvoiceResource;
use App\Models\Company;
use App\Models\PendingEntry;
use App\Services\Accounting\PendingEntries;
use App\Support\Currency;
use App\Support\ReportDateRangeFilter;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\HtmlString;

/** One list of everything waiting for the same step on its way into the books, taken one by one or many at once. */
trait ListsPendingEntries
{
    use InteractsWithTable;

    /** @return list<string> any of them opens the screen; each opens the list to its own kind */
    abstract protected static function permissions(): array;

    /** @return Builder<PendingEntry> */
    abstract protected static function pending(): Builder;

    public static function canAccess(): bool
    {
        return config('modules.mms_accounting', true) && (bool) auth()->user()?->canAny(static::permissions());
    }

    public static function getNavigationBadge(): ?string
    {
        return static::canAccess() && ($waiting = static::pending()->count()) > 0 ? (string) $waiting : null;
    }

    public static function getNavigationBadgeColor(): string
    {
        return 'warning';
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([EmbeddedTable::make()]);
    }

    private function pendingTable(Table $table, bool $toPost): Table
    {
        return $table
            ->query(fn (): Builder => static::pending()->with(['company', 'party', 'creator']))
            ->columns([
                TextColumn::make('type')->label(__('Type'))->badge()->color('gray')
                    ->formatStateUsing(fn (string $state): string => PendingEntries::types(true)[$state] ?? $state)
                    ->description(fn (PendingEntry $record): string => $record->displayNumber()),
                TextColumn::make('date')->label(__('Date'))->date()->sortable(),
                TextColumn::make('party.name')->label(__('Party'))->placeholder('—')->searchable()->wrap(),
                TextColumn::make('description')->label(__('Description'))->toggledHiddenOnPhone()
                    ->description(fn (PendingEntry $record): ?string => $record->reference)
                    ->placeholder('—')
                    ->searchable(['description', 'reference', 'number'])
                    ->limit(80)
                    ->wrap(),
                TextColumn::make('amount')->label(__('Amount'))->alignEnd()->sortable(['base_amount'])
                    ->formatStateUsing(fn (PendingEntry $record, $state) => Currency::of($state, $record->currency))
                    ->description(fn (PendingEntry $record) => $record->currency === Currency::CODE ? null : Currency::format($record->base_amount)),
                TextColumn::make('creator.name')->label(__('Prepared by'))->placeholder('—')->toggledHiddenOnPhone(),
                TextColumn::make('company.name')->label(__('Company'))->toggledHiddenOnPhone()
                    ->visible(fn (): bool => count(Company::withBooks()) > 1),
            ])
            ->defaultSort(fn (Builder $query): Builder => $query->orderBy('date')->orderBy('source_id'))
            ->filters([
                SelectFilter::make('type')->label(__('Type'))->multiple()->options(fn (): array => PendingEntries::types($toPost)),
                SelectFilter::make('company_id')->label(__('Company'))->options(fn (): array => Company::withBooks()),
                ReportDateRangeFilter::make(column: 'pending_entries.date', label: __('Period'), name: 'period'),
            ])
            ->recordUrl(fn (PendingEntry $record): ?string => self::pageOf($record))
            ->modelLabel(__('Transaction'))
            ->pluralModelLabel(__('Transactions'))
            ->paginationPageOptions([25, 50, 100]);
    }

    /** Its own page, for who may open it. */
    private static function pageOf(PendingEntry $entry): ?string
    {
        [$resource, $permission] = match ($entry->type) {
            'voucher' => [JournalVoucherResource::class, 'View:JournalVoucher'],
            MoneyEntryKind::RECEIPT->value => [ReceiptResource::class, 'View:MoneyEntry'],
            MoneyEntryKind::PAYMENT->value => [SupplierPaymentResource::class, 'View:MoneyEntry'],
            default => [TradeDocumentKind::from($entry->type)->isSale() ? TaxInvoiceResource::class : SupplierBillResource::class, 'View:TradeDocument'],
        };

        return auth()->user()->can($permission) ? $resource::getUrl('view', ['record' => $entry->source_id]) : null;
    }

    private function returnAction(): Action
    {
        return Action::make('return_to_draft')
            ->label(__('Return to Draft'))
            ->icon('heroicon-o-arrow-uturn-left')
            ->color('gray')
            ->requiresConfirmation()
            ->databaseTransaction(false)
            ->visible(fn (PendingEntry $record): bool => PendingEntries::mayReturn(auth()->user(), $record))
            ->action(fn (PendingEntry $record) => $this->told(app(PendingEntries::class)->returnToDraft(collect([$record]), auth()->user()), __('Returned to draft.')));
    }

    /** Each of the chosen stands by itself: those refused stay in the list, and are named with the reason. @param callable(Collection<int, PendingEntry>): array{done: int, refused: list<string>} $step */
    private function bulk(string $name, string $label, string $icon, string $color, string $about, string $done, callable $step): BulkAction
    {
        return BulkAction::make($name)
            ->label($label)
            ->icon($icon)
            ->color($color)
            ->requiresConfirmation()
            ->modalDescription($about)
            // Each is saved by itself, and the books are not held for all of them together.
            ->databaseTransaction(false)
            ->deselectRecordsAfterCompletion()
            ->action(function (Collection $records) use ($step, $done): void {
                set_time_limit(300);
                $this->told($step($records), $done);
            });
    }

    /** @param array{done: int, refused: list<string>} $result */
    private function told(array $result, string $done): void
    {
        if ($result['done'] > 0) {
            // The counts in the menu.
            $this->dispatch('refresh-sidebar');
            Notification::make()->success()->title($done)->body($result['done'] > 1 || $result['refused'] !== [] ? __('How many: :count', ['count' => $result['done']]) : null)->send();
        }

        if ($result['refused'] !== []) {
            $named = array_map(e(...), array_slice($result['refused'], 0, 10));
            $more = count($result['refused']) - count($named);

            Notification::make()->danger()->persistent()
                ->title(__('Could not continue').' ('.count($result['refused']).')')
                ->body(new HtmlString(implode('<br>', [...$named, ...($more > 0 ? [e(__('and :count more', ['count' => $more]))] : [])])))
                ->send();
        }
    }
}
