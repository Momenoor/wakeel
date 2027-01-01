<?php

namespace App\Filament\Mms\Pages\Accounting;

use App\Enums\VatCode;
use App\Filament\Mms\Clusters\Accounting\FinancialReports;
use App\Filament\Mms\Concerns\ReadsCompanyBooks;
use App\Filament\Mms\Resources\Companies\Schemas\CompanyForm;
use App\Filament\Mms\Resources\JournalVouchers\JournalVoucherResource;
use App\Filament\Support\BookActions;
use App\Filament\Support\BookFields;
use App\Filament\Support\EntryTable;
use App\Models\Company;
use App\Models\LedgerAccount;
use App\Models\VatEntry;
use App\Models\VatReturn;
use App\Services\Accounting\QuickBooksVat;
use App\Services\Accounting\SupplyEmirate;
use App\Services\Accounting\VatReturns as Returns;
use App\Support\Dates;
use App\Support\ReportExcelAction;
use App\Support\ScreenPermissions;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/** Accounting → VAT return: a period's boxes as the tax authority's form has them, and every entry in them (App\Services\Accounting\VatReturns). */
class VatReturns extends Page implements HasTable
{
    use ReadsCompanyBooks;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-calculator';

    protected static ?string $cluster = FinancialReports::class;

    protected static ?int $navigationSort = 2;

    protected static ?string $slug = 'vat-return';

    public static function getNavigationLabel(): string
    {
        return __('VAT return');
    }

    public function getTitle(): string
    {
        return __('VAT return');
    }

    protected function moreFiltersFromAddress(): array
    {
        return ['period' => array_key_first($this->periods())];
    }

    public function filtersForm(Schema $schema): Schema
    {
        return $schema
            ->components([
                Select::make('company_id')
                    ->label(__('Company'))
                    ->options(fn (): array => Company::withBooks())
                    ->selectablePlaceholder(false)
                    ->live()
                    ->afterStateUpdated(fn () => $this->filters['period'] = array_key_first($this->periods())),
                Select::make('period')
                    ->label(__('Period'))
                    ->options(fn (): array => array_map(fn (array $period): string => Dates::date($period[0]).' – '.Dates::date($period[1]), $this->periods()))
                    ->selectablePlaceholder(false)
                    ->live(),
            ])
            ->columns(['default' => 1, 'sm' => 2])
            ->statePath('filters');
    }

    /** @return array<string, array{Carbon, Carbon}> */
    private function periods(): array
    {
        $company = $this->company() ?? Company::query()->whereNotNull('books_start_on')->orderBy('name')->first();

        return $company ? app(Returns::class)->periods($company) : [];
    }

    private function company(): ?Company
    {
        return Company::query()->find($this->companyId());
    }

    /** The period's last day. */
    private function periodEnd(): Carbon
    {
        $periods = $this->periods();

        return $periods[$this->filters['period'] ?? ''][1] ?? (reset($periods)[1] ?? now()->endOfMonth()->startOfDay());
    }

    protected function heading(): string
    {
        $company = $this->company();

        if ($company === null) {
            return __('No company has its books open yet.');
        }

        [$from, $until] = app(Returns::class)->periodOf($company, $this->periodEnd());

        return __(':company, from :from until :until', ['company' => $company->displayName(), 'from' => Dates::date($from), 'until' => Dates::date($until)])
            .($company->trn ? ' — TRN '.$company->trn : '');
    }

    protected function reportHeaderComponents(): array
    {
        return [
            Section::make([EmbeddedSchema::make('filtersForm')])->extraAttributes(['class' => 'no-print']),
            Text::make(fn (): string => $this->heading())->weight('bold'),
            Text::make(fn (): string => $this->standing())->color(fn (): string => $this->filed() ? 'success' : 'warning'),
            Section::make(__('The return'))
                ->schema([
                    EntryTable::make('boxes', [
                        TextEntry::make('box')->label(__('Box')),
                        TextEntry::make('name')->label(__('Description'))->weight(EntryTable::totalWeight(...)),
                        EntryTable::amount('net', __('Amount')),
                        EntryTable::amount('vat', __('VAT amount')),
                    ], ['box' => '90px', 'net' => '150px', 'vat' => '150px'])->state(fn (): array => $this->boxes()),
                ]),
        ];
    }

    private function filed(): ?VatReturn
    {
        return ($company = $this->company()) ? app(Returns::class)->filed($company, $this->periodEnd()) : null;
    }

    private function standing(): string
    {
        return ($company = $this->company()) ? app(Returns::class)->standing($company, $this->periodEnd()) : '';
    }

    /** @return list<array<string, mixed>> */
    private function boxes(): array
    {
        return ($company = $this->company()) ? app(Returns::class)->rows($company, $this->periodEnd()) : [];
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('print')
                ->label(__('Print'))
                ->icon('heroicon-o-printer')
                ->color('gray')
                ->visible(fn (): bool => $this->company() !== null)
                ->url(fn (): string => route('accounting.vat-return.print', ['company' => $this->companyId(), 'until' => $this->periodEnd()->toDateString()]))
                ->openUrlInNewTab(),
            Action::make('file')
                ->label(__('Record as filed'))
                ->icon('heroicon-o-check-badge')
                ->color('success')
                ->modalDescription(__('File it on the tax authority\'s portal first. Here its entries are kept on it, and what is to be paid moves to "VAT due to the tax authority"; pay it by "Record its payment".'))
                ->schema([
                    DatePicker::make('filed_on')->label(__('Filed on'))->default(now())->maxDate(now())->required(),
                    TextInput::make('reference')->label(__('Reference'))->maxLength(255),
                ])
                ->authorize(fn (): bool => ScreenPermissions::can(ScreenPermissions::FILE_VAT_RETURN))
                ->visible(fn (): bool => $this->company() !== null && $this->filed() === null && $this->periodEnd()->isPast())
                ->action(fn (array $data) => BookFields::attempt(fn () => app(Returns::class)->file($this->company(), $this->periodEnd(), Carbon::parse($data['filed_on']), $data['reference'] ?? null, auth()->user()), __('Recorded as filed.'))),
            Action::make('pay')
                ->label(__('Record its payment'))
                ->icon('heroicon-o-banknotes')
                ->color('warning')
                ->modalDescription(__('A payment to the tax authority, sent for approval like any other.'))
                ->fillForm(fn (): array => ['date' => now()->toDateString(), 'amount' => number_format(app(Returns::class)->owed($this->filed()), 2, '.', '')])
                ->schema([
                    BookFields::account(__('Paid from'), fn () => LedgerAccount::query()->holdingMoney()->whereNull('currency'))->required(),
                    DatePicker::make('date')->label(__('Date'))->required(),
                    BookFields::amount('amount', __('Amount paid'))
                        ->helperText(function (Get $get): string {
                            $owed = app(Returns::class)->owed($this->filed());
                            $paid = (float) $get('amount');
                            $charges = Returns::charges($paid, $owed);

                            return __('Due: :amount.', ['amount' => number_format($owed, 2)]).' '.match (true) {
                                $charges > 0 => __('Bank charges: :amount.', ['amount' => number_format($charges, 2)]),
                                $paid < $owed => __('Still to pay after it: :amount.', ['amount' => number_format($owed - $paid, 2)]),
                                default => __('What is paid above it is entered as bank charges. A fine is not one: enter it on its own.'),
                            };
                        })
                        ->minValue(0.01)->live(onBlur: true)->required(),
                    TextInput::make('reference')->label(__('Reference'))->maxLength(255),
                ])
                ->authorize(fn (): bool => auth()->user()->can('Create:MoneyEntry'))
                ->visible(fn (): bool => ($filed = $this->filed()) !== null && app(Returns::class)->owed($filed) > 0)
                ->action(fn (array $data) => BookFields::attempt(fn () => app(Returns::class)->pay($this->filed(), LedgerAccount::query()->findOrFail($data['ledger_account_id']), (float) $data['amount'], Carbon::parse($data['date']), $data['reference'] ?? null, auth()->user()), __('Sent for approval.'))),
            BookActions::more([
                Action::make('add_from_before')
                    ->label(__('Add from before the books'))
                    ->icon('heroicon-o-plus')
                    ->color('gray')
                    ->modalDescription(__('Figures of this period from the program used before, dated before the books start. They are on the return only: the opening balances already have them.'))
                    ->schema([
                        Select::make('side')->label(__('Kind'))->options([VatEntry::OUTPUT => __('Sales'), VatEntry::INPUT => __('Expenses')])->default(VatEntry::OUTPUT)->selectablePlaceholder(false)->required()->live(),
                        Select::make('code')->label(__('VAT'))->options(collect(VatCode::optionsFor(false))->except(VatCode::OUT_OF_SCOPE->value)->all())->default(VatCode::STANDARD->value)->selectablePlaceholder(false)->required()->live(),
                        Select::make('emirate')->label(__('Emirate'))->options(SupplyEmirate::options())->default(SupplyEmirate::DEFAULT)->selectablePlaceholder(false)->required()
                            ->visible(fn (Get $get): bool => $get('side') === VatEntry::OUTPUT && BookFields::code($get('code')) === VatCode::STANDARD),
                        BookFields::amount('net', __('Before VAT'))->required(),
                        BookFields::amount('vat', __('VAT amount'))->default(0)->visible(fn (Get $get): bool => BookFields::code($get('code'))->hasVat()),
                        DatePicker::make('date')->label(__('Date'))->default(fn (): ?string => $this->company()?->books_start_on->copy()->subDay()->toDateString())->required(),
                        TextInput::make('description')->label(__('Description'))->required()->maxLength(255),
                    ])
                    ->authorize(fn (): bool => ScreenPermissions::can(ScreenPermissions::FILE_VAT_RETURN))
                    ->visible(fn (): bool => ($company = $this->company()) !== null && $this->filed() === null && app(Returns::class)->periodOf($company, $this->periodEnd())[0]->lt($company->books_start_on))
                    ->action(fn (array $data) => BookFields::attempt(fn () => app(Returns::class)->addFromBefore($this->company(), $data['side'], BookFields::code($data['code']), (float) $data['net'], (float) ($data['vat'] ?? 0), Carbon::parse($data['date']), $data['description'], $data['emirate'] ?? null), __('Added.'))),
                Action::make('from_quickbooks')
                    ->label(__('Bring in from QuickBooks'))
                    ->icon('heroicon-o-arrow-up-on-square-stack')
                    ->color('gray')
                    ->modalDescription(__('QuickBooks\' VAT Detail Report of the days before the books start, exported to Excel. It takes the place of all that was added from before the books. A payment to the tax authority is left out; VAT put on its account without a VAT code is taken as received with a fee of 5%. Check each line\'s emirate after.'))
                    ->schema([FileUpload::make('file')->label(__('VAT Detail Report'))->storeFiles(false)->rules(['extensions:xlsx,xlsm'])->required()])
                    ->authorize(fn (): bool => ScreenPermissions::can(ScreenPermissions::FILE_VAT_RETURN))
                    ->visible(fn (): bool => ($company = $this->company()) !== null && $this->filed() === null && app(Returns::class)->periodOf($company, $this->periodEnd())[0]->lt($company->books_start_on))
                    ->action(fn (array $data) => BookFields::attempt(function () use ($data): void {
                        $vat = app(QuickBooksVat::class);
                        $read = $vat->read($data['file']->getRealPath());
                        $done = $vat->bringIn($this->company(), $read['entries']);

                        Notification::make()->success()->title(__(':count lines added to the return.', ['count' => $done['added']]))
                            ->body(implode(' ', array_filter([
                                $read['payments'] > 0 ? __('Left out: :amount paid to the tax authority.', ['amount' => number_format($read['payments'], 2)]) : null,
                                $done['outside'] > 0 ? __('Left out: :count of other days.', ['count' => $done['outside']]) : null,
                            ])) ?: null)->persistent()->send();
                    })),
                Action::make('periods')
                    ->label(__('Change the periods'))
                    ->icon('heroicon-o-calendar-days')
                    ->color('gray')
                    ->modalDescription(__('As the company\'s VAT registration certificate has them. They cannot be changed once a return is filed.'))
                    ->fillForm(fn (): array => $this->company()->only(['vat_period_months', 'vat_first_month']))
                    ->schema(CompanyForm::vatPeriods(...))
                    ->authorize(fn (): bool => ScreenPermissions::can(ScreenPermissions::FILE_VAT_RETURN))
                    ->visible(fn (): bool => ($company = $this->company()) !== null && ! app(Returns::class)->periodsAreSet($company))
                    ->action(function (array $data): void {
                        BookFields::attempt(fn () => app(Returns::class)->changePeriods($this->company(), (int) $data['vat_period_months'], (int) ($data['vat_first_month'] ?? 1)), __('Saved.'));
                        // The one chosen may be no more.
                        $this->filters['period'] = array_key_first($this->periods());
                    }),
                Action::make('withdraw')
                    ->label(__('Take back the filing'))
                    ->icon('heroicon-o-arrow-uturn-left')
                    ->color('danger')
                    ->schema([TextInput::make('reason')->label(__('Reason'))->required()->maxLength(255)])
                    ->authorize(fn (): bool => ScreenPermissions::can(ScreenPermissions::WITHDRAW_VAT_RETURN))
                    ->visible(fn (): bool => $this->filed() !== null)
                    ->action(fn (array $data) => BookFields::attempt(fn () => app(Returns::class)->withdraw($this->filed(), auth()->user(), $data['reason']), __('The return is open again.'))),
            ]),
        ];
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn (): Builder => ($company = $this->company())
                ? app(Returns::class)->entries($company, $this->periodEnd())->with(['party', 'voucher'])
                : VatEntry::query()->whereRaw('1 = 0'))
            ->modelLabel(__('Entry'))
            ->pluralModelLabel(__('Entries'))
            ->defaultSort('date')
            ->emptyStateHeading(__('No VAT in this period'))
            ->columns([
                TextColumn::make('date')->label(__('Date'))->date()->sortable(),
                TextColumn::make('side')->label(__('Kind'))->formatStateUsing(fn (string $state): string => $state === VatEntry::OUTPUT ? __('Sales') : __('Expenses')),
                TextColumn::make('code')->toggledHiddenOnPhone()->label(__('VAT')),
                TextColumn::make('emirate')->toggledHiddenOnPhone()->label(__('Emirate'))->placeholder('—')
                    ->state(fn (VatEntry $record): ?string => $record->byEmirate() ? SupplyEmirate::label($record->emirate) : null),
                TextColumn::make('party.name')->toggledHiddenOnPhone()->label(__('Party'))->placeholder('—'),
                TextColumn::make('description')->toggledHiddenOnPhone()->label(__('Description'))->placeholder('—')->limit(60)->wrap(),
                TextColumn::make('voucher')->label(__('Voucher'))->color('primary')
                    ->state(fn (VatEntry $record): ?string => $record->voucher?->number())
                    ->url(fn (VatEntry $record): ?string => $record->voucher && auth()->user()->can('view', $record->voucher) ? JournalVoucherResource::getUrl('view', ['record' => $record->voucher]) : null)
                    ->placeholder(__('Before the books')),
                TextColumn::make('net')->label(__('Amount'))->aed()->alignEnd(),
                TextColumn::make('vat')->label(__('VAT amount'))->aed()->alignEnd(),
            ])
            ->recordActions([
                Action::make('emirate')
                    ->label(__('Change the emirate'))
                    ->iconButton()
                    ->icon('heroicon-o-map-pin')
                    ->color('gray')
                    ->fillForm(fn (VatEntry $record): array => ['emirate' => $record->emirate ?? SupplyEmirate::DEFAULT])
                    ->schema([Select::make('emirate')->label(__('Emirate'))->options(SupplyEmirate::options())->selectablePlaceholder(false)->required()])
                    ->authorize(fn (): bool => ScreenPermissions::can(ScreenPermissions::FILE_VAT_RETURN))
                    // Which line of the return it is on, and nothing of the books: until it is filed.
                    ->visible(fn (VatEntry $record): bool => $record->byEmirate() && $record->vat_return_id === null)
                    ->action(fn (VatEntry $record, array $data) => $record->update(['emirate' => $data['emirate']])),
                Action::make('delete')
                    ->label(__('Delete'))
                    ->iconButton()
                    ->icon('heroicon-o-trash')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->authorize(fn (): bool => ScreenPermissions::can(ScreenPermissions::FILE_VAT_RETURN))
                    // Added by hand, and on no return yet.
                    ->visible(fn (VatEntry $record): bool => $record->journal_voucher_id === null && $record->vat_return_id === null)
                    ->action(fn (VatEntry $record) => $record->delete()),
            ])
            ->headerActions([ReportExcelAction::make()]);
    }
}
