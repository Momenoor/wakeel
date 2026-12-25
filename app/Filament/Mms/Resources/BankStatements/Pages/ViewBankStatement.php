<?php

namespace App\Filament\Mms\Resources\BankStatements\Pages;

use App\Enums\TradeDocumentKind;
use App\Enums\VatCode;
use App\Filament\Concerns\PrintableReport;
use App\Filament\Mms\Resources\BankStatements\BankStatementResource;
use App\Filament\Mms\Resources\JournalVouchers\JournalVoucherResource;
use App\Filament\Mms\Resources\MoneyEntries\MoneyEntryResource;
use App\Filament\Support\BookActions;
use App\Filament\Support\BookFields;
use App\Filament\Support\CollectFields;
use App\Models\BankStatement;
use App\Models\BankStatementLine;
use App\Models\Company;
use App\Models\JournalLine;
use App\Models\LedgerAccount;
use App\Models\Matter;
use App\Models\TradeDocument;
use App\Models\VatReturn;
use App\Services\Accounting\BankReconciliation;
use App\Services\Accounting\ExchangeRates;
use App\Services\Accounting\VatReturns;
use App\Support\Dates;
use App\Support\MatterSearch;
use App\Support\ReportPrintAction;
use App\Support\Vat;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkAction;
use Filament\Actions\DeleteAction;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\ToggleButtons;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontWeight;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** One statement: the bank's lines, each with what it is in the books, or what the books have and the bank does not show yet. */
class ViewBankStatement extends ViewRecord implements HasTable
{
    use InteractsWithTable;
    use PrintableReport;

    protected static string $resource = BankStatementResource::class;

    /** The bank's lines, or the books' uncleared entries. */
    public string $side = 'bank';

    /** @var array<int, int>|null */
    private ?array $suggested = null;

    private function statement(): BankStatement
    {
        /** @var BankStatement */
        return $this->getRecord();
    }

    private function open(): bool
    {
        return ! $this->statement()->isClosed() && auth()->user()->can('update', $this->statement());
    }

    private function amount(float|int|string|null $amount): string
    {
        return ($this->statement()->account->currency ? $this->statement()->account->currency.' ' : '').number_format((float) $amount, 2);
    }

    /** @return array<int, int> bank line => entry */
    private function suggested(): array
    {
        return $this->suggested ??= $this->statement()->isClosed() ? [] : app(BankReconciliation::class)->suggestions($this->statement());
    }

    protected function reportHeaderComponents(): array
    {
        return [
            $this->summarySection(),
            Text::make(fn (): string => $this->side === 'bank'
                ? __('The lines of the bank')
                : __('In the books, and not shown by the bank until :date', ['date' => Dates::date($this->statement()->ends_on)]))->weight(FontWeight::Bold),
        ];
    }

    private function summarySection(): Section
    {
        $summary = fn (): array => once(fn (): array => app(BankReconciliation::class)->summary($this->statement()));
        $figure = fn (string $name, string $label): TextEntry => TextEntry::make($name)->label($label)->state(fn (): string => $this->amount($summary()[$name]))->extraAttributes(['class' => 'tabular-nums']);

        return Section::make(fn (): string => BankStatementResource::getRecordTitle($this->statement()).' — '.$this->statement()->company->displayName())
            ->description(fn (): string => $this->statement()->isClosed()
                ? __('Reconciled by :name on :date.', ['name' => $this->statement()->closer?->name ?? '—', 'date' => Dates::date($this->statement()->closed_at)])
                : __(':count lines to match.', ['count' => $summary()['open']]))
            ->schema([
                $figure('books', __('In the books'))->weight(FontWeight::Bold),
                $figure('in_transit', __('Received, not shown by the bank yet')),
                $figure('outstanding', __('Paid, not shown by the bank yet')),
                $figure('from_before', __('From before the books started, not shown yet'))
                    ->visible(fn (): bool => $summary()['from_before'] !== 0.0),
                $figure('bank', __('At the bank'))->weight(FontWeight::Bold)
                    ->helperText(fn (): string => __('Started with :amount', ['amount' => $this->amount($this->statement()->opening_balance)])),
                TextEntry::make('missing')->label(__('Missing from its lines'))->color('danger')
                    ->state(fn (): string => $this->amount($summary()['missing']))
                    ->visible(fn (): bool => $summary()['missing'] !== 0.0),
            ])
            ->columns(['default' => 1, 'sm' => 2, 'xl' => 5]);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('take_suggestions')
                ->label(fn (): string => __('Match the :count found', ['count' => count($this->suggested())]))
                ->icon('heroicon-o-check-circle')
                ->color('success')
                ->requiresConfirmation()
                ->modalDescription(__('Each line is matched with the entry shown beside it: the same amount, close in date or with the same number.'))
                ->visible(fn (): bool => $this->open() && $this->suggested() !== [])
                ->action(fn () => $this->step(function (BankReconciliation $bank): void {
                    $count = $bank->matchSuggested($this->statement(), auth()->user());
                    Notification::make()->success()->title(__(':count matched.', ['count' => $count]))->send();
                })),
            Action::make('close_statement')
                ->label(__('Reconcile'))
                ->icon('heroicon-o-lock-closed')
                ->color('primary')
                ->requiresConfirmation()
                ->modalDescription(__('Every line is matched, and the statement goes on from the one before it. After this, nothing on it changes.'))
                ->visible(fn (): bool => $this->open())
                ->action(fn () => $this->step(fn (BankReconciliation $bank) => $bank->close($this->statement(), auth()->user()), __('Reconciled.'))),
            Action::make('reopen_statement')
                ->label(__('Open it again'))
                ->icon('heroicon-o-lock-open')
                ->color('danger')
                ->requiresConfirmation()
                ->authorize(fn (): bool => auth()->user()->can('reopen', $this->statement()))
                ->visible(fn (): bool => $this->statement()->isClosed())
                ->action(fn () => $this->step(fn (BankReconciliation $bank) => $bank->reopen($this->statement()), __('Open again.'))),
            Action::make('switch_side')
                ->label(fn (): string => $this->side === 'bank' ? __('Not shown by the bank yet') : __('The lines of the bank'))
                ->icon('heroicon-o-arrows-right-left')
                ->color('gray')
                ->action(function (): void {
                    $this->side = $this->side === 'bank' ? 'books' : 'bank';
                    $this->resetTable();
                }),
            Action::make('add_line')
                ->label(__('Add a transaction'))
                ->icon('heroicon-o-plus')
                ->color('gray')
                ->schema(fn (): array => $this->lineFields(collect: true))
                ->fillForm(fn (): array => $this->nextLine())
                ->modalSubmitActionLabel(__('Add'))
                ->extraModalFooterActions(fn (Action $action): array => [$action->makeModalSubmitAction('add_another', ['another' => true])->label(__('Add, and another'))])
                ->visible(fn (): bool => $this->open())
                ->action(function (array $data, array $arguments, Action $action, Schema $schema): void {
                    // Fees ticked: collected and in the books with it, or none of it.
                    $collected = ($data['fees'] ?? []) !== [] || ($data['allocations'] ?? []) !== [];

                    if (! $this->step(fn (BankReconciliation $bank) => DB::transaction(function () use ($bank, $data, $collected): void {
                        $line = $bank->write($this->statement(), self::lineData($data));

                        if ($collected) {
                            $this->collect($bank, $line, $data);
                        }
                    }), $collected ? __('Collected, posted and matched.') : __('Added.'))) {
                        $action->halt();
                    }
                    if ($arguments['another'] ?? false) {
                        $schema->fill($this->nextLine());
                        $action->halt();
                    }
                }),
            BookActions::more([
                ReportPrintAction::make(),
                DeleteAction::make()
                    ->modalDescription(__('Its matches go with it. The entries of the books stay.'))
                    ->visible(fn (): bool => ! $this->statement()->isClosed()),
            ]),
        ];
    }

    /** @return list<Component> */
    private function lineFields(bool $collect = false): array
    {
        $collect = $collect && $this->collects();

        return [
            Grid::make(2)->schema([
                DatePicker::make('date')->label(__('Date'))->minDate(fn () => $this->statement()->starts_on)->maxDate(fn () => $this->statement()->ends_on)->required(),
                ToggleButtons::make('way')->label(__('In or out'))->options(['in' => __('In'), 'out' => __('Out')])->colors(['in' => 'success', 'out' => 'danger'])->grouped()->live()->required(),
                BookFields::in(BookFields::amount('amount', __('Amount')), fn (): string => $this->statement()->account->currencyCode())->minValue(0.01)->live(onBlur: true)->required(),
                TextInput::make('reference')->label(__('Reference'))->maxLength(255),
            ]),
            TextInput::make('description')->label(__('Description'))->maxLength(500)->required(),
            ...($collect ? [CollectFields::matter(), ...$this->collectFields(fn (Get $get): float => (float) $get('amount'), fn (Get $get): bool => $get('way') === 'in')] : [BookFields::matter()]),
        ];
    }

    /** Whether money in here can be collected on a matter's fees: in dirhams, by whoever records receipts. */
    private function collects(): bool
    {
        return $this->statement()->account->currency === null && auth()->user()->can('Post:MoneyEntry');
    }

    /** @return list<Component> */
    private function collectFields(Closure $amount, ?Closure $when = null): array
    {
        return CollectFields::make(fn (): Company => $this->statement()->company, $amount, $when);
    }

    /** @param array<string, mixed> $data */
    private function collect(BankReconciliation $bank, BankStatementLine $line, array $data): void
    {
        $bank->enterCollections($this->statement(), $line, Matter::query()->withTrashed()->findOrFail($data['matter_id']), $data, auth()->user());
    }

    /** The next to add: on the day of the last one. @return array<string, mixed> */
    private function nextLine(): array
    {
        return ['date' => ($this->statement()->lines()->reorder('id', 'desc')->first()?->date ?? $this->statement()->starts_on)->toDateString(), 'way' => 'in'];
    }

    /** @param array<string, mixed> $data @return array<string, mixed> */
    private static function lineData(array $data): array
    {
        return [...$data, 'amount' => ($data['way'] === 'out' ? -1 : 1) * abs((float) $data['amount'])];
    }

    public function table(Table $table): Table
    {
        return $this->side === 'bank' ? $this->bankTable($table) : $this->booksTable($table);
    }

    private function bankTable(Table $table): Table
    {
        return $table
            ->query(fn (): Builder => BankStatementLine::query()->where('bank_statement_id', $this->statement()->getKey())->with(['match.entries.voucher', 'match.lines', 'matter']))
            ->modelLabel(__('Transaction'))
            ->pluralModelLabel(__('Transactions'))
            ->defaultSort('position')
            ->paginated([50, 100, 'all'])
            ->defaultPaginationPageOption(100)
            ->emptyStateHeading(__('No movements'))
            ->columns([
                TextColumn::make('date')->label(__('Date'))->date(),
                TextColumn::make('description')->label(__('Description'))->searchable()->wrap()
                    ->description(fn (BankStatementLine $record): ?string => $record->reference),
                TextColumn::make('amount')->label(__('Amount'))->alignEnd()->formatStateUsing(fn ($state): string => number_format((float) $state, 2))
                    ->color(fn (BankStatementLine $record): string => (float) $record->amount < 0 ? 'danger' : 'success'),
                TextColumn::make('matter')->toggledHiddenOnPhone()->label(__('Matter'))->placeholder('—')->wrap()
                    ->state(fn (BankStatementLine $record): ?string => $record->matter ? MatterSearch::label($record->matter, short: true) : null),
                TextColumn::make('in_books')->label(__('In the books'))->wrap()
                    ->state(fn (BankStatementLine $record): string => $this->inBooks($record))
                    ->color(fn (BankStatementLine $record): ?string => match (true) {
                        ! $record->isOpen() => null,
                        isset($this->suggested()[$record->getKey()]) => 'primary',
                        default => 'warning',
                    })
                    ->description(fn (BankStatementLine $record): ?string => $record->isOpen() && isset($this->suggested()[$record->getKey()]) ? __('Found: match it if it is the same') : null),
            ])
            ->recordActions([
                Action::make('accept')
                    ->label(__('Match'))
                    ->icon('heroicon-o-check')
                    ->color('success')
                    ->visible(fn (BankStatementLine $record): bool => $this->open() && $record->isOpen() && isset($this->suggested()[$record->getKey()]))
                    ->action(fn (BankStatementLine $record) => $this->step(fn (BankReconciliation $bank) => $bank->match($this->statement(), [(int) $record->getKey()], [$this->suggested()[$record->getKey()]], auth()->user()))),
                ActionGroup::make([
                    $this->chooseAction(),
                    $this->enterAction(),
                    $this->collectionsAction(),
                    Action::make('link_matter')
                        ->label(__('Link to a matter'))
                        ->icon('heroicon-o-scale')
                        ->modalDescription(__('Shown on the transaction, and taken with it when it is entered in the books. An entry already in the books keeps the matter it was entered with.'))
                        ->fillForm(fn (BankStatementLine $record): array => ['matter_id' => $record->matter_id])
                        ->schema([BookFields::matter()])
                        ->action(fn (BankStatementLine $record, array $data) => $this->step(fn (BankReconciliation $bank) => $bank->linkMatter($this->statement(), $record, filled($data['matter_id'] ?? null) ? (int) $data['matter_id'] : null), __('Saved'))),
                    Action::make('edit_line')
                        ->label(__('Edit'))
                        ->icon('heroicon-o-pencil-square')
                        ->schema($this->lineFields())
                        ->fillForm(fn (BankStatementLine $record): array => [...$record->only(['description', 'reference', 'matter_id']), 'date' => $record->date->toDateString(), 'way' => (float) $record->amount < 0 ? 'out' : 'in', 'amount' => number_format(abs((float) $record->amount), 2, '.', '')])
                        ->visible(fn (BankStatementLine $record): bool => $record->isOpen())
                        ->action(fn (BankStatementLine $record, array $data) => $this->step(fn (BankReconciliation $bank) => $bank->write($this->statement(), self::lineData($data), $record), __('Saved'))),
                    Action::make('from_before')
                        ->label(__('From before the books started'))
                        ->icon('heroicon-o-clock')
                        ->requiresConfirmation()
                        ->modalDescription(__('A cheque written, or money deposited, before the books started: it is in the opening balance already.'))
                        ->visible(fn (BankStatementLine $record): bool => $record->isOpen())
                        ->action(fn (BankStatementLine $record) => $this->step(fn (BankReconciliation $bank) => $bank->markFromBefore($this->statement(), $record, true))),
                    Action::make('unmatch')
                        ->label(__('Take the match back'))
                        ->icon('heroicon-o-x-mark')
                        ->color('danger')
                        ->visible(fn (BankStatementLine $record): bool => ! $record->isOpen())
                        ->action(fn (BankStatementLine $record) => $this->step(fn (BankReconciliation $bank) => $record->match
                            ? $bank->unmatch($this->statement(), $record->match)
                            : $bank->markFromBefore($this->statement(), $record, false))),
                    DeleteAction::make()->visible(fn (BankStatementLine $record): bool => $record->isOpen() && $this->open()),
                ])->visible(fn (): bool => $this->open()),
            ]);
    }

    /** What a line is in the books, or most likely is. */
    private function inBooks(BankStatementLine $line): string
    {
        $entries = match (true) {
            $line->from_before => null,
            $line->match !== null => $line->match->entries,
            isset($this->suggested()[$line->getKey()]) => JournalLine::query()->with('voucher')->whereKey($this->suggested()[$line->getKey()])->get(),
            default => collect(),
        };

        return match (true) {
            $entries === null => __('From before the books started'),
            $entries->isEmpty() => __('Not found'),
            default => $entries->map(fn (JournalLine $entry): string => self::describe($entry))->implode("\n"),
        };
    }

    private static function describe(JournalLine $entry): string
    {
        return $entry->voucher->number().' · '.Dates::date($entry->voucher->date).' · '.mb_strimwidth((string) $entry->voucher->description, 0, 90, '…');
    }

    private function chooseAction(): Action
    {
        $options = fn (Collection $rows, callable $label): array => $rows->mapWithKeys(fn ($row): array => [$row->getKey() => $label($row)])->all();

        return Action::make('choose')
            ->label(__('Choose what it is'))
            ->icon('heroicon-o-magnifying-glass')
            ->modalDescription(fn (BankStatementLine $record): string => $this->amount($record->amount).' — '.$record->description)
            ->schema([
                CheckboxList::make('entries')
                    ->label(__('In the books'))
                    ->options(fn (): array => $options(
                        app(BankReconciliation::class)->uncleared($this->statement())->with('voucher')->orderByDesc('journal_vouchers.date')->limit(300)->get(),
                        fn (JournalLine $entry): string => number_format((float) $entry->getAttribute('moved'), 2).' · '.self::describe($entry),
                    ))
                    ->searchable()
                    ->required(),
                CheckboxList::make('others')
                    ->label(__('Together with these lines of the bank'))
                    ->helperText(__('One entry the bank shows in parts, such as salaries sent one by one.'))
                    ->options(fn (BankStatementLine $record): array => $options(
                        $this->statement()->lines()->open()->whereKeyNot($record->getKey())->get(),
                        fn (BankStatementLine $line): string => number_format((float) $line->amount, 2).' · '.Dates::date($line->date).' · '.mb_strimwidth((string) $line->description, 0, 80, '…'),
                    ))
                    ->searchable(),
            ])
            ->visible(fn (BankStatementLine $record): bool => $record->isOpen())
            ->action(fn (BankStatementLine $record, array $data) => $this->step(fn (BankReconciliation $bank) => $bank->match($this->statement(), [(int) $record->getKey(), ...array_map(intval(...), $data['others'] ?? [])], array_map(intval(...), $data['entries']), auth()->user()), __('Matched.')));
    }

    /** Money in from a matter: its fees ticked, and one step for the collection, the invoice, the receipt and the match. */
    private function collectionsAction(): Action
    {
        return Action::make('collections')
            ->label(__('Collect a matter\'s fees'))
            ->icon('heroicon-o-banknotes')
            ->modalDescription(fn (BankStatementLine $record): string => $this->amount($record->amount).' — '.$record->description)
            ->fillForm(fn (BankStatementLine $record): array => ['matter_id' => $record->matter_id, 'party_id' => CollectFields::customer($record->matter_id)])
            ->schema(fn (BankStatementLine $record): array => [
                CollectFields::matter()->required(),
                ...$this->collectFields(fn (): float => (float) $record->amount),
            ])
            ->authorize(fn (): bool => $this->collects())
            ->visible(fn (BankStatementLine $record): bool => $record->isOpen() && (float) $record->amount > 0)
            ->action(function (BankStatementLine $record, array $data, Action $action): void {
                if (! $this->step(fn (BankReconciliation $bank) => $this->collect($bank, $record, $data), __('Collected, posted and matched.'))) {
                    $action->halt();
                }
            });
    }

    private function enterAction(): Action
    {
        $gross = fn (?BankStatementLine $record): float => abs((float) $record?->amount);
        // VAT within what moved: of 105, 5.
        $within = fn (VatCode $code, float $amount): float => $code === VatCode::REVERSE_CHARGE ? $code->vatOn($amount) : ($code->hasVat() ? round($amount - $amount / (1 + Vat::fraction()), 2) : 0.0);

        // Neither a bill nor a VAT return: an account of its own.
        $plain = fn (Get $get): bool => blank($get('trade_document_id')) && blank($get('vat_return_id'));

        return Action::make('enter')
            ->label(__('Enter it in the books'))
            ->icon('heroicon-o-plus-circle')
            ->modalDescription(fn (BankStatementLine $record): string => $this->amount($record->amount).' — '.$record->description)
            ->schema(fn (BankStatementLine $record): array => [
                Select::make('trade_document_id')
                    ->label((float) $record->amount > 0 ? __('Invoice it settles') : __('Bill it pays'))
                    ->options(fn (): array => TradeDocument::query()->outstanding((float) $record->amount > 0 ? TradeDocumentKind::INVOICE : TradeDocumentKind::BILL)
                        ->where('trade_documents.company_id', $this->statement()->company_id)
                        ->where('trade_documents.currency', $this->statement()->account->currencyCode())
                        ->withOpen()->with('party')->get()
                        ->mapWithKeys(fn (TradeDocument $document): array => [$document->getKey() => $document->optionLabel((float) $document->getAttribute('open'))])->all())
                    ->searchable()
                    ->live()
                    ->visible(fn (Get $get): bool => blank($get('vat_return_id'))),
                Select::make('vat_return_id')
                    ->label(__('VAT return it pays'))
                    ->helperText(__('What was paid above what is due is entered as bank charges.'))
                    ->options(fn (): array => $this->vatReturns($record))
                    ->live()
                    ->visible(fn (Get $get): bool => blank($get('trade_document_id')) && $this->vatReturns($record) !== []),
                BookFields::account(__('Account'))
                    ->default(fn (): ?int => (float) $record->amount < 0 && preg_match('/charge|fee|commission|عمولة|رسوم/iu', (string) $record->description) === 1 ? (int) LedgerAccount::system('bank_charges')->getKey() : null)
                    ->visible(fn (Get $get): bool => $plain($get))
                    ->required(),
                BookFields::party(__('Party'), (float) $record->amount > 0 ? 'customer' : 'supplier')->visible(fn (Get $get): bool => $plain($get)),
                BookFields::matter()->default($record->matter_id)->visible(fn (Get $get): bool => $plain($get)),
                BookFields::vatCode((float) $record->amount > 0, fn (): float => $gross($record))
                    ->default(VatCode::OUT_OF_SCOPE->value)
                    ->afterStateUpdated(fn (Get $get, Set $set) => $set('vat', $within(BookFields::code($get('vat_code')), $gross($record))))
                    ->visible(fn (Get $get): bool => $plain($get)),
                BookFields::in(BookFields::amount('vat', __('VAT within it')), fn (): string => $this->statement()->account->currencyCode())
                    ->default(0)->minValue(0)
                    ->visible(fn (Get $get): bool => $plain($get) && BookFields::code($get('vat_code'))->hasVat()),
                BookFields::rate(fn (): string => $this->statement()->account->currencyCode())
                    ->default(fn (): ?float => app(ExchangeRates::class)->on($this->statement()->account->currencyCode(), $record->date)),
                TextInput::make('description')->label(__('Description'))->default(mb_substr((string) $record->description, 0, 255))->maxLength(255),
            ])
            ->authorize(fn (): bool => auth()->user()->can('Post:MoneyEntry'))
            ->visible(fn (BankStatementLine $record): bool => $record->isOpen())
            ->action(function (BankStatementLine $record, array $data): void {
                $this->step(function (BankReconciliation $bank) use ($record, $data): void {
                    $entry = filled($data['vat_return_id'] ?? null)
                        ? $bank->payVatReturn($this->statement(), $record, VatReturn::query()->findOrFail($data['vat_return_id']), auth()->user())
                        : $bank->enter($this->statement(), $record, [...$data, 'vat_code' => BookFields::code($data['vat_code'] ?? null)], auth()->user());

                    $entry->isPosted()
                        ? Notification::make()->success()->title(__('Posted and matched.'))->send()
                        : Notification::make()->warning()->title($entry->isDraft() ? __('A payment draft was made. Send it for approval: once posted, it is matched here.') : __('The payment is sent for approval: once posted, it is matched here.'))
                            ->actions([Action::make('open')->label(__('Open it'))->url(MoneyEntryResource::urlOf($entry))])->persistent()->send();
                });
            });
    }

    /** The VAT returns money out of a dirham account may pay. @return array<int, string> */
    private function vatReturns(BankStatementLine $line): array
    {
        if ((float) $line->amount >= 0 || $this->statement()->account->currency !== null) {
            return [];
        }

        $returns = app(VatReturns::class);

        return $returns->unpaid((int) $this->statement()->company_id)
            ->mapWithKeys(fn (VatReturn $return): array => [$return->getKey() => Dates::date($return->starts_on).' – '.Dates::date($return->ends_on).' — '.number_format($returns->owed($return), 2)])->all();
    }

    private function booksTable(Table $table): Table
    {
        return $table
            ->query(fn (): Builder => app(BankReconciliation::class)->uncleared($this->statement())->with('voucher'))
            ->modelLabel(__('Entry'))
            ->pluralModelLabel(__('Entries'))
            ->defaultSort('journal_vouchers.date')
            ->paginated([50, 100, 'all'])
            ->defaultPaginationPageOption(100)
            ->emptyStateHeading(__('The bank shows everything the books have'))
            ->columns([
                TextColumn::make('voucher.date')->label(__('Date'))->date(),
                TextColumn::make('number')->label(__('Journal voucher'))->state(fn (JournalLine $record): string => $record->voucher->number())->color('primary')
                    ->url(fn (JournalLine $record): ?string => auth()->user()->can('view', $record->voucher) ? JournalVoucherResource::getUrl('view', ['record' => $record->journal_voucher_id]) : null),
                TextColumn::make('voucher.description')->label(__('Description'))->wrap(),
                TextColumn::make('moved')->label(__('Amount'))->alignEnd()->formatStateUsing(fn ($state): string => number_format((float) $state, 2))
                    ->color(fn ($state): string => (float) $state < 0 ? 'danger' : 'success'),
            ])
            ->toolbarActions([
                BulkAction::make('cancel_each_other')
                    ->label(__('They cancel each other'))
                    ->icon('heroicon-o-scale')
                    ->requiresConfirmation()
                    ->modalDescription(__('Entries that add up to nothing and the bank will never show, such as one corrected by another.'))
                    ->visible(fn (): bool => $this->open())
                    ->deselectRecordsAfterCompletion()
                    ->action(fn (Collection $records) => $this->step(fn (BankReconciliation $bank) => $bank->match($this->statement(), [], $records->modelKeys(), auth()->user()), __('Matched.'))),
            ]);
    }

    /** Whether it was done. */
    private function step(callable $step, ?string $done = null): bool
    {
        $went = BookFields::attempt(fn () => $step(app(BankReconciliation::class)), $done);
        $this->suggested = null;
        $this->getRecord()->refresh();

        return $went;
    }
}
