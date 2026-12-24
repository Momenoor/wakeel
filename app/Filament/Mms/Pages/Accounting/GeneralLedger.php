<?php

namespace App\Filament\Mms\Pages\Accounting;

use App\Filament\Mms\Clusters\Accounting\Ledger;
use App\Filament\Mms\Concerns\ReadsCompanyBooks;
use App\Filament\Mms\Resources\JournalVouchers\JournalVoucherResource;
use App\Models\JournalLine;
use App\Models\LedgerAccount;
use App\Models\Party;
use App\Services\Accounting\ExchangeRates;
use App\Services\Accounting\LedgerReports;
use App\Support\Currency;
use App\Support\Dates;
use App\Support\MatterSearch;
use App\Support\ReportExcelAction;
use App\Support\ReportPrintAction;
use BackedEnum;
use Filament\Forms\Components\Select;
use Filament\Pages\Page;
use Filament\Schemas\Components\Text;
use Filament\Tables\Columns\Summarizers\Sum;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;

/** Accounting → General ledger: an account's entries (a group's: of every account under it) with their running balance. */
class GeneralLedger extends Page implements HasTable
{
    use ReadsCompanyBooks {
        reportHeaderComponents as private bookHeaderComponents;
    }

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-book-open';

    protected static ?string $cluster = Ledger::class;

    protected static ?int $navigationSort = 2;

    /** Looked up once per request. */
    private ?float $opening = null;

    public static function getNavigationLabel(): string
    {
        return __('General ledger');
    }

    public function getTitle(): string
    {
        return __('General ledger');
    }

    protected function moreFilters(): array
    {
        return [
            Select::make('account_id')
                ->label(__('Account'))
                ->options(fn (): array => LedgerAccount::options())
                ->searchable()
                ->live(),
            Select::make('party_id')
                ->label(__('Party'))
                ->searchable()
                ->getSearchResultsUsing(fn (string $search): array => Party::query()->where('name', 'like', '%'.$search.'%')->orderBy('name')->limit(50)->pluck('name', 'id')->all())
                ->getOptionLabelUsing(fn ($value): ?string => Party::query()->find($value)?->name)
                ->placeholder(__('All'))
                ->live(),
        ];
    }

    protected function moreFiltersFromAddress(): array
    {
        return ['account_id' => LedgerAccount::query()->whereKey((int) request()->query('account'))->value('id'), 'party_id' => Party::query()->whereKey((int) request()->query('party'))->value('id')];
    }

    private function account(): ?LedgerAccount
    {
        return LedgerAccount::query()->find((int) ($this->filters['account_id'] ?? 0));
    }

    private function partyId(): ?int
    {
        return ((int) ($this->filters['party_id'] ?? 0)) ?: null;
    }

    private function opening(): float
    {
        return $this->opening ??= app(LedgerReports::class)->balanceBefore($this->companyId(), $this->account()?->withDescendantIds() ?? [], $this->from(), $this->partyId());
    }

    public function updatedFilters(): void
    {
        $this->opening = null;
        $this->resetPage($this->getTablePaginationPageName());
    }

    protected function reportHeaderComponents(): array
    {
        return [
            ...$this->bookHeaderComponents(),
            Text::make(fn (): string => ($account = $this->account()) === null
                ? __('Choose an account.')
                : __(':account: opening balance :amount', ['account' => $account->label(), 'amount' => self::balance($this->opening())])),
            Text::make(fn (): ?string => $this->inItsCurrency())->visible(fn (): bool => $this->inItsCurrency() !== null),
        ];
    }

    /** What an account in another currency has at the period's end. */
    private function inItsCurrency(): ?string
    {
        $account = $this->account();

        return $account?->currency === null ? null : __('Balance in its currency at :date: :amount', [
            'date' => Dates::date($this->until()),
            'amount' => Currency::plain(app(LedgerReports::class)->currencyBalance($this->companyId(), $account, $this->until()), $account->currency),
        ]);
    }

    /** "1,200.00 Dr" or "1,200.00 Cr". */
    private static function balance(float $amount): string
    {
        return number_format(abs($amount), 2).match (true) {
            round($amount, 2) > 0 => ' '.__('Dr'),
            round($amount, 2) < 0 => ' '.__('Cr'),
            default => '',
        };
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn () => app(LedgerReports::class)
                ->entries($this->companyId(), $this->account()?->withDescendantIds() ?? [], $this->from(), $this->until(), $this->partyId())
                ->with(['voucher', 'account', 'matter', 'party']))
            ->modelLabel(__('Entry'))
            ->pluralModelLabel(__('Entries'))
            ->paginated([50, 100, 'all'])
            ->defaultPaginationPageOption(50)
            // In the order the running balance adds them up.
            ->defaultKeySort(false)
            ->emptyStateHeading(__('No entries in this period'))
            ->columns([
                TextColumn::make('voucher.date')
                    ->label(__('Date'))
                    ->date(),
                TextColumn::make('voucher.sequence')
                    ->label(__('Voucher'))
                    ->state(fn (JournalLine $record): string => $record->voucher->number())
                    ->url(fn (JournalLine $record): ?string => auth()->user()->can('view', $record->voucher)
                        ? JournalVoucherResource::getUrl('view', ['record' => $record->journal_voucher_id])
                        : null),
                TextColumn::make('account.code')->toggledHiddenOnPhone()
                    ->label(__('Account'))
                    ->state(fn (JournalLine $record): string => $record->account->label())
                    ->visible(fn (): bool => (bool) $this->account()?->is_group),
                TextColumn::make('description')->toggledHiddenOnPhone()
                    ->label(__('Description'))
                    ->state(fn (JournalLine $record): string => $record->description ?: (string) $record->voucher->description)
                    ->wrap(),
                TextColumn::make('matter_id')->toggledHiddenOnPhone()
                    ->label(__('Matter'))
                    ->state(fn (JournalLine $record): ?string => $record->matter ? MatterSearch::label($record->matter, short: true) : null)
                    ->placeholder('—'),
                TextColumn::make('party.name')->toggledHiddenOnPhone()
                    ->label(__('Party'))
                    ->placeholder('—'),
                TextColumn::make('debit')
                    ->label(__('Debit'))
                    ->aed()
                    ->alignEnd()
                    ->summarize(Sum::make()->label(__('Total'))->aed()),
                TextColumn::make('credit')
                    ->label(__('Credit'))
                    ->aed()
                    ->alignEnd()
                    ->summarize(Sum::make()->label(__('Total'))->aed()),
                TextColumn::make('currency_amount')
                    ->label(__('In its currency'))
                    ->formatStateUsing(fn (JournalLine $record, $state) => Currency::of($state, $record->currency))
                    ->placeholder('—')
                    ->alignEnd()
                    ->visible(fn (): bool => ExchangeRates::inUse()),
                TextColumn::make('running')
                    ->label(__('Balance'))
                    ->state(fn (JournalLine $record): string => self::balance($this->opening() + (float) $record->running))
                    ->alignEnd(),
            ])
            ->headerActions([ReportPrintAction::make(), ReportExcelAction::make()]);
    }
}
