<?php

namespace App\Filament\Mms\Concerns;

use App\Enums\BookEntryStatus;
use App\Enums\TradeDocumentKind;
use App\Filament\Mms\Pages\Accounting\GeneralLedger;
use App\Filament\Mms\Resources\MoneyEntries\ReceiptResource;
use App\Filament\Mms\Resources\MoneyEntries\SupplierPaymentResource;
use App\Filament\Mms\Resources\Parties\PartyResource;
use App\Filament\Mms\Resources\Parties\Schemas\PartyForm;
use App\Filament\Mms\Resources\TradeDocuments\SupplierBillResource;
use App\Filament\Mms\Resources\TradeDocuments\TaxInvoiceResource;
use App\Filament\Support\BookActions;
use App\Filament\Support\BookFields;
use App\Filament\Support\ContactFields;
use App\Models\Company;
use App\Models\LedgerAccount;
use App\Models\Party;
use App\Models\TradeDocument;
use App\Support\ReportExcelAction;
use BezhanSalleh\FilamentShield\Traits\HasPageShield;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/** The office's customers, or its suppliers: the parties marked so, and any invoiced or billed. They are parties, as all others are. */
trait ListsTradingParties
{
    use HasPageShield {
        HasPageShield::canAccess as private shieldCanAccess;
        HasPageShield::shouldRegisterNavigation as private shieldShouldRegisterNavigation;
    }
    use InteractsWithTable;

    /** Its customers, not its suppliers. */
    abstract protected static function sale(): bool;

    public static function canAccess(): bool
    {
        return config('modules.mms_accounting', true) && static::shieldCanAccess();
    }

    public static function shouldRegisterNavigation(): bool
    {
        return config('modules.mms_accounting', true) && static::shieldShouldRegisterNavigation();
    }

    public static function getNavigationLabel(): string
    {
        return static::sale() ? __('Customers') : __('Suppliers');
    }

    public function getTitle(): string
    {
        return static::getNavigationLabel();
    }

    private static function role(): string
    {
        return static::sale() ? 'customer' : 'supplier';
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([EmbeddedTable::make()]);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('add')
                ->label(static::sale() ? __('Add a customer') : __('Add a supplier'))
                ->icon('heroicon-o-plus')
                ->visible(fn (): bool => auth()->user()->can('create', Party::class))
                ->schema([
                    PartyForm::existingNotice(),
                    TextInput::make('name')
                        ->label(__('Name'))
                        ->required()
                        ->maxLength(255)
                        ->live(onBlur: true)
                        // A letter or two apart from one there already: said, not refused.
                        ->helperText(fn (Get $get): ?string => PartyForm::existingMatch($get('name')) === null && ($like = Party::likelyDuplicates($get('name')))->isNotEmpty()
                            ? __('Likely already in the system:').' '.$like->take(5)->pluck('name')->implode('، ')
                            : null),
                    TextInput::make('name_en')->label(__('Name in English'))->maxLength(255),
                    BookFields::trn(),
                    ContactFields::phone(),
                    ContactFields::email(),
                    Textarea::make('address')->label(__('Address'))->rows(2),
                ])
                ->action(fn (array $data) => $this->add($data)),
        ];
    }

    /** A party there already by the name (a matter's, say) becomes a customer too, rather than being entered twice. */
    private function add(array $data): void
    {
        $party = Party::query()->findOrFail(PartyForm::createOrUse([...$data, 'role' => ['role' => [static::role()]]]));

        if (blank($party->trn) && filled($data['trn'] ?? null)) {
            $party->update(['trn' => $data['trn']]);
        }

        Notification::make()->success()->title(__('Added.'))->body($party->name)->send();
    }

    public function table(Table $table): Table
    {
        $kinds = array_map(fn (TradeDocumentKind $kind): string => $kind->value, array_filter(TradeDocumentKind::cases(), fn (TradeDocumentKind $kind): bool => $kind->isSale() === static::sale()));
        $owed = TradeDocument::query()
            ->selectRaw('ROUND(COALESCE(SUM('.TradeDocument::openSql(inDirhams: true).'), 0), 2)')
            ->whereColumn('trade_documents.party_id', 'parties.id')
            ->where('trade_documents.kind', (static::sale() ? TradeDocumentKind::INVOICE : TradeDocumentKind::BILL)->value)
            ->where('trade_documents.status', BookEntryStatus::POSTED->value);

        return $table
            ->query(fn (): Builder => Party::query()
                ->select('parties.*')
                ->selectSub($owed, 'owed')
                ->where(fn (Builder $query) => $query
                    ->where(fn (Builder $query) => $query->withRole(static::role()))
                    ->orWhereIn('parties.id', TradeDocument::query()->select('party_id')->whereNotNull('party_id')->whereIn('kind', $kinds))))
            ->modelLabel(static::sale() ? __('Customer') : __('Supplier'))
            ->pluralModelLabel(static::getNavigationLabel())
            ->defaultSort('name')
            ->columns([
                TextColumn::make('name')
                    ->label(__('Name'))
                    ->description(fn (Party $record): ?string => $record->name_en)
                    ->searchable(['name', 'name_en'])
                    ->sortable()
                    ->wrap(),
                TextColumn::make('trn')->toggledHiddenOnPhone()
                    ->label(__('Tax registration number (TRN)'))
                    ->placeholder('—')
                    ->searchable(),
                TextColumn::make('phone')->toggledHiddenOnPhone()
                    ->label(__('Phone'))
                    ->badge()
                    ->limitList(2)
                    ->searchable(),
                TextColumn::make('email')->toggledHiddenOnPhone()
                    ->label(__('Email'))
                    ->badge()
                    ->limitList(2)
                    ->searchable(),
                TextColumn::make('owed')
                    ->label(static::sale() ? __('Owes the office') : __('Owed by the office'))
                    ->aed()
                    ->alignEnd()
                    ->sortable(),
            ])
            ->filters([
                Filter::make('owing')
                    ->label(__('With something owed'))
                    ->query(fn (Builder $query): Builder => $query->whereRaw('('.$owed->toRawSql().') <> 0')),
            ])
            ->recordUrl(fn (Party $record): ?string => auth()->user()->can('view', $record) ? PartyResource::getUrl('view', ['record' => $record]) : null)
            ->recordActions([
                Action::make('statement')
                    ->label(__('Account statement'))
                    ->icon('heroicon-o-document-text')
                    ->iconButton()
                    ->tooltip(__('Account statement'))
                    ->visible(fn (): bool => GeneralLedger::canAccess() && Company::withBooks() !== [])
                    ->url(fn (Party $record): string => GeneralLedger::getUrl([
                        'account' => LedgerAccount::system(static::sale() ? 'receivables' : 'payables')->getKey(),
                        'party' => $record->getKey(),
                    ])),
                Action::make('edit')
                    ->label(__('Edit'))
                    ->icon('heroicon-o-pencil-square')
                    ->iconButton()
                    ->tooltip(__('Edit'))
                    ->visible(fn (Party $record): bool => auth()->user()->can('update', $record))
                    ->url(fn (Party $record): string => PartyResource::getUrl('edit', ['record' => $record])),
                ActionGroup::make([
                    BookActions::new('new_document', static::sale() ? __('New tax invoice') : __('New supplier bill'), 'heroicon-o-document-plus', static::sale() ? TaxInvoiceResource::class : SupplierBillResource::class),
                    BookActions::new('new_money', static::sale() ? __('Record a receipt') : __('Pay'), 'heroicon-o-banknotes', static::sale() ? ReceiptResource::class : SupplierPaymentResource::class),
                ]),
            ])
            ->headerActions([ReportExcelAction::make()]);
    }
}
