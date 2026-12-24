<?php

namespace App\Filament\Mms\Resources\FixedAssets;

use App\Filament\Concerns\HasModuleGate;
use App\Filament\Mms\Clusters\Accounting\Ledger;
use App\Filament\Mms\Resources\FixedAssets\Pages\ManageFixedAssets;
use App\Filament\Support\BookFields;
use App\Models\Company;
use App\Models\FixedAsset;
use App\Models\JournalLine;
use App\Models\LedgerAccount;
use App\Services\Accounting\FixedAssets;
use App\Support\Dates;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\Summarizers\Sum;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/** Accounting → Fixed assets: what the office owns, and its depreciation (App\Services\Accounting\FixedAssets). */
class FixedAssetResource extends Resource
{
    use HasModuleGate;

    protected static ?string $model = FixedAsset::class;

    protected static string|null|BackedEnum $navigationIcon = 'heroicon-o-computer-desktop';

    protected static ?string $cluster = Ledger::class;

    protected static ?int $navigationSort = 4;

    protected static ?string $recordTitleAttribute = 'name';

    protected static bool $isGloballySearchable = false;

    public static function moduleGateKey(): string
    {
        return 'mms_accounting';
    }

    public static function getModelLabel(): string
    {
        return __('Fixed asset');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Fixed assets');
    }

    /** One out of the books is changed by nobody, a super administrator included. */
    public static function canEdit(Model $record): bool
    {
        return $record instanceof FixedAsset && $record->disposed_on === null && parent::canEdit($record);
    }

    public static function form(Schema $schema): Schema
    {
        $recorded = fn (?FixedAsset $record): bool => $record !== null && $record->depreciations()->exists();

        return $schema
            ->components([
                BookFields::company(),
                Select::make('journal_line_id')
                    ->label(__('Its purchase in the books'))
                    ->helperText(__('Bought since the books started: chosen here, its cost and day come with it.'))
                    ->options(fn (Get $get, ?FixedAsset $record): array => $get('company_id')
                        ? app(FixedAssets::class)->purchasesNotRegistered((int) $get('company_id'))->latest('id')->limit(200)->get()
                            ->when($record?->purchase, fn ($lines) => $lines->push($record->purchase))
                            ->mapWithKeys(fn (JournalLine $line): array => [$line->getKey() => Dates::date($line->voucher->date).' · '.number_format((float) $line->debit, 2).' · '.($line->description ?: $line->voucher->description)])->all()
                        : [])
                    ->searchable()
                    ->live()
                    ->afterStateUpdated(function ($state, Set $set): void {
                        if ($line = JournalLine::query()->with('voucher')->find($state)) {
                            $set('ledger_account_id', $line->ledger_account_id);
                            $set('party_id', $line->party_id);
                            $set('cost', $line->debit);
                            $set('bought_on', $line->voucher->date->toDateString());
                            $set('in_service_on', $line->voucher->date->toDateString());
                            $set('name', $line->description);
                        }
                    }),
                TextInput::make('name')->label(__('Name'))->required()->maxLength(255),
                TextInput::make('serial_number')->label(__('Serial number'))->maxLength(255),
                BookFields::account(__('Account'), fn () => FixedAssets::accounts())->required()->disabled($recorded),
                BookFields::party(__('Supplier'), 'supplier'),
                DatePicker::make('bought_on')->label(__('Bought on'))->required()->live(onBlur: true)
                    ->afterStateUpdated(fn ($state, Get $get, Set $set) => blank($get('in_service_on')) ? $set('in_service_on', $state) : null),
                DatePicker::make('in_service_on')->label(__('In use since'))->helperText(__('Depreciated from this month on.'))->required()->afterOrEqual('bought_on'),
                BookFields::amount('cost', __('Cost'))->helperText(__('Before VAT, when the VAT is recovered.'))->minValue(0.01)->required(),
                BookFields::amount('residual', __('Worth at the end'))->default(0)->minValue(0)->required(),
                TextInput::make('life_months')->label(__('Years of use'))->numeric()->minValue(0.5)->maxValue(50)->step(0.5)->required()
                    ->helperText(__('Such as 3 for computers, 5 for furniture and vehicles: as your accountant sets it.'))
                    ->formatStateUsing(fn ($state): ?float => blank($state) ? null : round((int) $state / 12, 2))
                    ->dehydrateStateUsing(fn ($state): int => (int) round((float) $state * 12)),
                BookFields::amount('opening_depreciation', __('Depreciated before the books started'))->default(0)->minValue(0)->required()->disabled($recorded)
                    ->helperText(__('For one in the opening balances. What is left is spread over the time left.')),
                BookFields::account(__('Accumulated depreciation on'), fn () => LedgerAccount::query()->postable()->where('type', 'asset')->where('holds_money', false), 'accumulated_account_id')
                    ->placeholder(fn (): string => LedgerAccount::system('accumulated_depreciation')->label())->disabled($recorded),
                BookFields::account(__('Depreciation expense on'), fn () => LedgerAccount::query()->postable()->where('type', 'expense'), 'expense_account_id')
                    ->placeholder(fn (): string => LedgerAccount::system('depreciation')->label())->disabled($recorded),
                Textarea::make('notes')->label(__('Notes'))->rows(2)->columnSpanFull(),
            ])
            ->columns(2);
    }

    public static function table(Table $table): Table
    {
        $disposed = fn (FixedAsset $record): bool => $record->disposed_on !== null;

        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['account', 'company', 'party'])->withSum('depreciations as recorded', 'amount'))
            ->columns([
                TextColumn::make('number')->label(__('Number'))->state(fn (FixedAsset $record): string => $record->number()),
                TextColumn::make('name')->label(__('Name'))->searchable(['name', 'serial_number'])->sortable()->wrap()
                    ->description(fn (FixedAsset $record): ?string => $disposed($record) ? __('Out of the books on :date: :reason', ['date' => Dates::date($record->disposed_on), 'reason' => $record->disposal_reason]) : $record->serial_number),
                TextColumn::make('account')->toggledHiddenOnPhone()->label(__('Account'))->state(fn (FixedAsset $record): string => $record->account->displayName()),
                TextColumn::make('company')->toggledHiddenOnPhone()->label(__('Company'))->state(fn (FixedAsset $record): string => $record->company->displayName()),
                TextColumn::make('in_service_on')->toggledHiddenOnPhone()->label(__('In use since'))->date()->sortable(),
                TextColumn::make('life_months')->toggledHiddenOnPhone()->label(__('Years of use'))->state(fn (FixedAsset $record): string => (string) round($record->life_months / 12, 1)),
                TextColumn::make('cost')->label(__('Cost'))->aed()->alignEnd()->sortable()->summarize(Sum::make()->label(__('Total'))->aed()),
                TextColumn::make('accumulated')->label(__('Depreciated'))->state(fn (FixedAsset $record): float => $record->accumulated())->aed()->alignEnd(),
                TextColumn::make('book_value')->label(__('Worth in the books'))->state(fn (FixedAsset $record): float => $record->bookValue())->aed()->alignEnd(),
            ])
            ->defaultSort('id', 'desc')
            ->filters([
                SelectFilter::make('company_id')->label(__('Company'))->options(fn (): array => Company::withBooks()),
                SelectFilter::make('ledger_account_id')->label(__('Account'))->options(fn (): array => LedgerAccount::options(LedgerAccount::query()->whereIn('id', FixedAsset::query()->select('ledger_account_id')))),
                TernaryFilter::make('owned')->label(__('Still owned'))->default(true)
                    ->queries(true: fn (Builder $query) => $query->whereNull('disposed_on'), false: fn (Builder $query) => $query->whereNotNull('disposed_on'), blank: fn (Builder $query) => $query),
            ])
            ->recordActions([
                EditAction::make()->iconButton(),
                ActionGroup::make([
                    Action::make('dispose')
                        ->label(__('Sold or thrown away'))
                        ->icon('heroicon-o-archive-box-x-mark')
                        ->color('danger')
                        ->modalDescription(__('Its cost and depreciation leave the books. What it was sold for is a tax invoice on the account "Gain or loss on assets sold".'))
                        ->schema([
                            DatePicker::make('date')->label(__('Date'))->default(now())->required(),
                            TextInput::make('reason')->label(__('Reason'))->required()->maxLength(255),
                        ])
                        ->authorize('dispose')
                        ->visible(fn (FixedAsset $record): bool => ! $disposed($record))
                        ->action(fn (FixedAsset $record, array $data) => BookFields::attempt(fn () => app(FixedAssets::class)->dispose($record, Carbon::parse($data['date']), $data['reason'], auth()->user()), __('Posted.'))),
                    Action::make('take_disposal_back')
                        ->label(__('It is still owned'))
                        ->icon('heroicon-o-arrow-uturn-left')
                        ->schema([DatePicker::make('date')->label(__('Date'))->default(fn (FixedAsset $record): string => max(now()->toDateString(), $record->disposed_on->toDateString()))->minDate(fn (FixedAsset $record): Carbon => $record->disposed_on)->required()])
                        ->authorize('dispose')
                        ->visible($disposed)
                        ->action(fn (FixedAsset $record, array $data) => BookFields::attempt(fn () => app(FixedAssets::class)->takeDisposalBack($record, auth()->user(), Carbon::parse($data['date'])), __('Posted.'))),
                    DeleteAction::make()->visible(fn (FixedAsset $record): bool => ! $disposed($record) && ! $record->depreciations()->exists()),
                ]),
            ])
            ->emptyStateHeading(__('No fixed assets yet'))
            ->emptyStateDescription(__('Those in the opening balances are entered with what they were depreciated until then.'));
    }

    public static function getPages(): array
    {
        return ['index' => ManageFixedAssets::route('/')];
    }
}
