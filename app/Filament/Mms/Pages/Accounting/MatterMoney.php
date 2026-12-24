<?php

namespace App\Filament\Mms\Pages\Accounting;

use App\Enums\MoneyMethod;
use App\Enums\TradeDocumentKind;
use App\Filament\Mms\Concerns\ReadsCompanyBooks;
use App\Filament\Mms\Resources\MoneyEntries\MoneyEntryResource;
use App\Filament\Mms\Resources\TradeDocuments\TaxInvoiceResource;
use App\Filament\Support\BookFields;
use App\Models\Allocation;
use App\Models\Company;
use App\Models\Fee;
use App\Models\LedgerAccount;
use App\Models\Matter;
use App\Models\MoneyEntry;
use App\Models\Party;
use App\Models\TradeDocument;
use App\Services\Accounting\MatterCollections;
use App\Services\Accounting\TradeDocuments;
use App\Support\MatterSearch;
use App\Support\ReportExcelAction;
use App\Support\ReportPrintAction;
use BackedEnum;
use Filament\Actions\BulkAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Text;
use Filament\Tables\Columns\Summarizers\Sum;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use RuntimeException;

/**
 * Accounting → Matter fees and collections: what the matters collected and is not in the books yet, their fees to be
 * invoiced, and where the two no longer agree (App\Services\Accounting\MatterCollections).
 */
class MatterMoney extends Page implements HasTable
{
    use ReadsCompanyBooks {
        reportHeaderComponents as private bookHeaderComponents;
    }

    private const COLLECTIONS = 'collections';

    private const FEES = 'fees';

    private const DIFFERENCES = 'differences';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-link';

    protected static ?int $navigationSort = 5;

    public static function getNavigationLabel(): string
    {
        return __('Matter fees and collections');
    }

    public function getTitle(): string
    {
        return __('Matter fees and collections');
    }

    protected function moreFilters(): array
    {
        return [
            Select::make('view')
                ->label(__('Show'))
                ->options([
                    self::COLLECTIONS => __('Collections to record'),
                    self::FEES => __('Fees to invoice'),
                    self::DIFFERENCES => __('Changed since'),
                ])
                ->selectablePlaceholder(false)
                ->live(),
        ];
    }

    protected function moreFiltersFromAddress(): array
    {
        return [
            'view' => self::COLLECTIONS,
            // Whatever is left since the books started, not this year's alone.
            'from' => Company::query()->whereNotNull('books_start_on')->min('books_start_on') ?? now()->startOfYear()->toDateString(),
        ];
    }

    /** The table is another one with each view. */
    public function updatedFilters(): void
    {
        $this->resetTable();
    }

    private function view(): string
    {
        return (string) ($this->filters['view'] ?? self::COLLECTIONS);
    }

    protected function reportHeaderComponents(): array
    {
        return [
            ...$this->bookHeaderComponents(),
            Text::make(fn (): string => match ($this->view()) {
                self::FEES => __('Fees on no invoice, and not yet collected into the books. A fee the court pays without an invoice needs none: it is income when its collection is recorded.'),
                self::DIFFERENCES => __('Changed or deleted on its matter after it entered the books. A receipt: cancel it and record the collection again. An invoice: issue a credit note.'),
                default => __('On an invoiced fee, a collection settles the invoice. On any other, it is income and VAT on the day. Office shares go to the partner\'s current account.'),
            }),
        ];
    }

    private function company(): ?Company
    {
        return Company::query()->find($this->companyId());
    }

    public function table(Table $table): Table
    {
        return match ($this->view()) {
            self::FEES => $this->feesTable($table),
            self::DIFFERENCES => $this->differencesTable($table),
            default => $this->collectionsTable($table),
        };
    }

    private function collectionsTable(Table $table): Table
    {
        return $table
            ->query(fn (): Builder => $this->within(app(MatterCollections::class)->pending($this->company() ?? new Company), 'allocations.date')->with(['fee', 'matter' => fn ($query) => $query->withTrashed()]))
            ->modelLabel(__('Collection'))
            ->pluralModelLabel(__('Collections'))
            ->defaultSort('date')
            ->emptyStateHeading(__('Every collection is in the books'))
            ->columns([
                TextColumn::make('date')->label(__('Date'))->date()->sortable(),
                $this->matterColumn(),
                TextColumn::make('fee.type')->label(__('Type'))->badge(),
                TextColumn::make('description')->toggledHiddenOnPhone()->label(__('Notes'))->placeholder('—')->limit(60)->wrap(),
                TextColumn::make('amount')->label(__('Amount'))->aed()->alignEnd()->sortable()
                    ->summarize(Sum::make()->label(__('Total'))->aed()),
            ])
            ->toolbarActions([
                BulkAction::make('record')
                    ->label(__('Record in the books'))
                    ->icon('heroicon-o-book-open')
                    ->color('success')
                    ->modalDescription(__('One receipt for each matter and date, posted at once.'))
                    ->schema([
                        BookFields::moneyAccount(__('Received in'))->required(),
                        BookFields::method(),
                        TextInput::make('reference')->label(__('Cheque or transfer number'))->maxLength(255),
                        DatePicker::make('date')->label(__('Date'))->helperText(__('Empty: each on its own date.')),
                        Select::make('settles_id')
                            ->label(__('Owed before the books started'))
                            ->helperText(__('Only when these settle a balance brought from before: it is not income again.'))
                            ->options(fn (): array => TradeDocument::query()->outstanding(TradeDocumentKind::INVOICE)
                                ->where('trade_documents.is_opening', true)->where('trade_documents.company_id', $this->companyId())
                                ->withOpen()->with('party')->get()
                                ->mapWithKeys(fn (TradeDocument $invoice): array => [$invoice->getKey() => $invoice->optionLabel((float) $invoice->open)])->all())
                            ->searchable(),
                    ])
                    ->authorize(fn (): bool => auth()->user()->can('Post:MoneyEntry'))
                    ->deselectRecordsAfterCompletion()
                    ->action(fn (Collection $records, array $data) => $this->record($records, $data)),
            ])
            ->headerActions([ReportPrintAction::make(), ReportExcelAction::make()]);
    }

    /** @param Collection<int, Allocation> $records */
    private function record(Collection $records, array $data): void
    {
        $done = 0;
        $refused = [];
        $waiting = 0;

        foreach ($records->sortBy('date')->groupBy(fn (Allocation $allocation): string => $allocation->matter_id.'.'.$allocation->date->toDateString()) as $group) {
            try {
                $entry = app(MatterCollections::class)->record(
                    $this->company() ?? throw new RuntimeException(__('No company has its books open yet.')),
                    $group,
                    LedgerAccount::query()->findOrFail($data['ledger_account_id']),
                    $data['method'] instanceof MoneyMethod ? $data['method'] : MoneyMethod::from($data['method']),
                    $data['reference'] ?? null,
                    filled($data['date'] ?? null) ? Carbon::parse($data['date']) : null,
                    auth()->user(),
                    filled($data['settles_id'] ?? null) ? TradeDocument::query()->findOrFail($data['settles_id']) : null,
                );
                $entry->isPosted() ? $done++ : $waiting++;
            } catch (RuntimeException $refusal) {
                $matter = $group->first()->matter()->withTrashed()->first();
                $refused[] = ($matter ? MatterSearch::label($matter, short: true).': ' : '').$refusal->getMessage();
            }
        }

        if ($done > 0) {
            Notification::make()->success()->title(__(':count receipts recorded.', ['count' => $done]))->send();
        }
        if ($waiting > 0) {
            Notification::make()->warning()->title(__(':count payment drafts made: more was taken off than collected. Send them for approval.', ['count' => $waiting]))->persistent()->send();
        }
        if ($refused !== []) {
            Notification::make()->danger()->title(__('Could not continue'))->body(implode("\n", array_unique(array_slice($refused, 0, 5))))->persistent()->send();
        }
    }

    private function feesTable(Table $table): Table
    {
        return $table
            ->query(fn (): Builder => $this->within(app(TradeDocuments::class)->feesToInvoice($this->company() ?? new Company), 'fees.date')->with(['matter' => fn ($query) => $query->withTrashed()]))
            ->modelLabel(__('Fee'))
            ->pluralModelLabel(__('Fees'))
            ->defaultSort('date')
            ->emptyStateHeading(__('No fee is waiting for an invoice'))
            ->columns([
                TextColumn::make('date')->label(__('Date'))->date()->sortable(),
                $this->matterColumn(),
                TextColumn::make('type')->label(__('Type'))->badge(),
                TextColumn::make('description')->toggledHiddenOnPhone()->label(__('Description'))->placeholder('—')->limit(60)->wrap(),
                TextColumn::make('amount')->label(__('Before VAT'))->aed()->alignEnd()->summarize(Sum::make()->label(__('Total'))->aed()),
                TextColumn::make('vat')->label(__('VAT amount'))->aed()->alignEnd()->summarize(Sum::make()->label(__('Total'))->aed()),
            ])
            ->toolbarActions([
                BulkAction::make('invoice')
                    ->label(__('Make a tax invoice'))
                    ->icon('heroicon-o-document-currency-dollar')
                    ->color('success')
                    ->modalDescription(__('One draft invoice of the fees chosen, a line each. Check it, then issue it.'))
                    ->schema(fn (Collection $records): array => [
                        BookFields::party(__('Customer'), 'customer')
                            // The matter's own parties first.
                            ->options(fn (): array => $this->partiesOf($records))
                            ->required(),
                        DatePicker::make('date')->label(__('Invoice date'))->default(now())->required(),
                        DatePicker::make('due_date')->label(__('Due date'))->afterOrEqual('date'),
                    ])
                    ->authorize(fn (): bool => auth()->user()->can('Create:TradeDocument'))
                    ->action(function (Collection $records, array $data): void {
                        $invoice = null;

                        if (BookFields::attempt(function () use ($records, $data, &$invoice): void {
                            $invoice = app(TradeDocuments::class)->draftFromFees($this->company(), $records, Party::query()->findOrFail($data['party_id']), Carbon::parse($data['date']), filled($data['due_date'] ?? null) ? Carbon::parse($data['due_date']) : null);
                        })) {
                            $this->redirect(TaxInvoiceResource::getUrl('view', ['record' => $invoice]));
                        }
                    }),
            ])
            ->headerActions([ReportPrintAction::make(), ReportExcelAction::make()]);
    }

    private function differencesTable(Table $table): Table
    {
        return $table
            ->records(fn (): Collection => ($company = $this->company()) ? app(MatterCollections::class)->differences($company) : collect())
            ->paginated(false)
            ->emptyStateHeading(__('The matters and the books agree'))
            ->columns([
                TextColumn::make('what')->label(__('What')),
                TextColumn::make('matter')->label(__('Matter'))
                    ->state(fn (array $record): ?string => MatterSearch::labels([(int) $record['matter_id']], short: true)[(int) $record['matter_id']] ?? null)
                    ->placeholder('—'),
                TextColumn::make('number')->label(__('In the books'))->color('primary')
                    ->url(fn (array $record): ?string => match (true) {
                        isset($record['entry_id']) => MoneyEntryResource::urlOf(MoneyEntry::query()->find($record['entry_id'])),
                        isset($record['document_id']) => TaxInvoiceResource::urlOf(TradeDocument::query()->find($record['document_id'])),
                        default => null,
                    }),
                TextColumn::make('books')->label(__('Amount in the books'))->aed()->alignEnd(),
                TextColumn::make('matter_amount')->label(__('Amount on the matter'))->state(fn (array $record): ?float => $record['matter'])->aed()->placeholder(__('Deleted'))->alignEnd(),
            ])
            ->headerActions([ReportPrintAction::make()]);
    }

    private function matterColumn(): TextColumn
    {
        return TextColumn::make('matter_id')
            ->label(__('Matter'))
            ->state(fn (Allocation|Fee $record): ?string => $record->matter ? MatterSearch::label($record->matter, short: true) : null)
            ->searchable(query: fn (Builder $query, string $search) => $query->whereIn($query->qualifyColumn('matter_id'), array_keys(MatterSearch::options($search, 200))))
            ->wrap();
    }

    private function within(Builder $query, string $column): Builder
    {
        return $query->where($column, '>=', $this->from())->where($column, '<', Carbon::parse($this->until())->addDay()->toDateString());
    }

    /** @return array<int, string> */
    private function partiesOf(Collection $fees): array
    {
        return Party::query()
            ->whereIn('id', Matter::query()->withTrashed()->whereKey($fees->pluck('matter_id')->unique()->all())
                ->join('matter_party', 'matter_party.matter_id', '=', 'matters.id')->select('matter_party.party_id'))
            ->orderBy('name')->pluck('name', 'id')->all();
    }
}
