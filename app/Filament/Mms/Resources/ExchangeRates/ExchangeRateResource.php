<?php

namespace App\Filament\Mms\Resources\ExchangeRates;

use App\Filament\Concerns\HasModuleGate;
use App\Filament\Mms\Clusters\Accounting\Banking;
use App\Filament\Mms\Resources\ExchangeRates\Pages\ManageExchangeRates;
use App\Models\ExchangeRate;
use App\Support\Currency;
use BackedEnum;
use Closure;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Support\Carbon;

/** Accounting → Exchange rates: what one of each currency is in dirhams, from a day on (App\Services\Accounting\ExchangeRates). */
class ExchangeRateResource extends Resource
{
    use HasModuleGate;

    protected static ?string $model = ExchangeRate::class;

    protected static string|null|BackedEnum $navigationIcon = 'heroicon-o-currency-dollar';

    protected static ?string $cluster = Banking::class;

    protected static ?int $navigationSort = 2;

    protected static bool $isGloballySearchable = false;

    public static function moduleGateKey(): string
    {
        return 'mms_accounting';
    }

    public static function getModelLabel(): string
    {
        return __('Exchange rate');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Exchange rates');
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Select::make('currency')
                    ->label(__('Currency'))
                    ->options(Currency::options(foreignOnly: true))
                    ->searchable()
                    ->required(),
                DatePicker::make('date')
                    ->label(__('From'))
                    ->default(now())
                    ->required()
                    ->rule(fn (Get $get, ?ExchangeRate $record): Closure => function (string $attribute, mixed $value, Closure $fail) use ($get, $record): void {
                        if (ExchangeRate::query()->whereKeyNot($record?->getKey())->where('currency', $get('currency'))->whereDate('date', Carbon::parse($value))->exists()) {
                            $fail(__('This currency already has a rate on that day.'));
                        }
                    }),
                TextInput::make('rate')
                    ->label(__('Dirhams for one'))
                    ->helperText(__('As the UAE Central Bank publishes it: tax invoices are converted at its rate on the date of supply.'))
                    ->numeric()
                    ->minValue(0.000001)
                    ->maxValue(1000000)
                    ->formatStateUsing(fn ($state): ?string => blank($state) ? null : Currency::rate($state))
                    ->required()
                    ->columnSpanFull(),
            ])
            ->columns(2);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('currency')->label(__('Currency'))->formatStateUsing(fn (string $state): string => Currency::options()[$state] ?? $state)->searchable()->sortable(),
                TextColumn::make('date')->label(__('From'))->date()->sortable(),
                TextColumn::make('rate')->label(__('Dirhams for one'))->formatStateUsing(fn ($state): string => Currency::rate($state))->alignEnd(),
                TextColumn::make('creator.name')->toggledHiddenOnPhone()->label(__('Entered by'))->placeholder('—'),
            ])
            ->defaultSort('date', 'desc')
            ->filters([SelectFilter::make('currency')->label(__('Currency'))->options(Currency::options(foreignOnly: true))->searchable()])
            ->recordActions([EditAction::make()->iconButton(), DeleteAction::make()->iconButton()])
            ->emptyStateHeading(__('No exchange rates yet'))
            ->emptyStateDescription(__('The US dollar is taken at 3.6725 until one is entered.'));
    }

    public static function getPages(): array
    {
        return ['index' => ManageExchangeRates::route('/')];
    }
}
