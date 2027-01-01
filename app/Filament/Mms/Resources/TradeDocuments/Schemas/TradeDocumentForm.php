<?php

namespace App\Filament\Mms\Resources\TradeDocuments\Schemas;

use App\Enums\CreditReason;
use App\Enums\TradeDocumentKind;
use App\Enums\VatCode;
use App\Filament\Support\BookFields;
use App\Filament\Support\CollectFields;
use App\Filament\Support\InvoiceTemplateField;
use App\Filament\Support\TradeItemFields;
use App\Filament\Support\TradeLinesImport;
use App\Models\LedgerAccount;
use App\Models\Matter;
use App\Models\Party;
use App\Models\TradeDocument;
use App\Services\Accounting\SupplyEmirate;
use App\Support\Currency;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Repeater\TableColumn;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;

class TradeDocumentForm
{
    public static function configure(Schema $schema, bool $sale): Schema
    {
        $isNote = fn (?TradeDocument $record): bool => (bool) $record?->kind->reduces();

        return $schema
            ->components([
                Section::make(fn (?TradeDocument $record): string => (string) ($record?->kind->getLabel() ?? ($sale ? __('Tax invoice') : __('Supplier bill'))))
                    ->description(fn (?TradeDocument $record): ?string => $record?->credits ? __('On :number. Leave on it only what is credited.', ['number' => $record->credits->displayNumber()]) : null)
                    ->schema([
                        BookFields::company()
                            // A template is of a company.
                            ->afterStateUpdated(fn (Set $set) => $sale ? $set('letter_template_id', null) : null),
                        BookFields::party($sale ? __('Customer') : __('Supplier'), $sale ? 'customer' : 'supplier')
                            // From a customer's or supplier's row (BookActions::new()).
                            ->default(fn (): ?int => Party::query()->whereKey(request()->integer('party'))->value('id'))
                            ->required()
                            ->live()
                            ->disabled($isNote),
                        ...($sale ? [] : [
                            TextInput::make('number')
                                ->label(__('Supplier\'s invoice number'))
                                ->required()
                                ->maxLength(60),
                        ]),
                        DatePicker::make('date')
                            ->label($sale ? __('Invoice date') : __('Date'))
                            ->default(now())
                            ->required()
                            ->live(onBlur: true)
                            ->afterStateUpdated(fn (Get $get, Set $set, ?TradeDocument $record) => $isNote($record) || $get('currency') === Currency::CODE ? null : BookFields::fillRate($get, $set)),
                        ...($sale ? [
                            DatePicker::make('supply_date')
                                ->label(__('Date of supply'))
                                ->helperText(__('Only when it differs from the invoice date.')),
                        ] : []),
                        DatePicker::make('due_date')
                            ->label(__('Due date'))
                            ->afterOrEqual('date')
                            ->hidden($isNote),
                        // Its court, or its party, comes with it.
                        BookFields::matter()
                            ->live()
                            ->afterStateUpdated(fn (Get $get, Set $set, $state) => $sale && blank($get('party_id')) ? $set('party_id', CollectFields::customer($state)) : null),
                        ...($sale ? [
                            Select::make('emirate')
                                ->label(__('Emirate on the VAT return'))
                                ->options(SupplyEmirate::options())
                                ->placeholder(fn (Get $get): string => __('By the customer and the court: :emirate', ['emirate' => SupplyEmirate::label(SupplyEmirate::of(Party::remembered($get('party_id')), filled($get('matter_id')) ? Matter::query()->withTrashed()->find($get('matter_id')) : null))]))
                                ->disabled($isNote),
                        ] : []),
                        ...($sale ? [InvoiceTemplateField::make()] : []),
                        // A note is in what it reduces is in, at its rate.
                        BookFields::currency()->disabled($isNote),
                        BookFields::rate()->disabled($isNote),
                        TextInput::make('reference')
                            ->label(__('Reference'))
                            ->maxLength(255),
                        Select::make('credit_reason')
                            ->label(__('Why it is credited, by the VAT law'))
                            ->options(CreditReason::class)
                            ->visible(fn (?TradeDocument $record): bool => $record?->kind === TradeDocumentKind::CREDIT_NOTE)
                            ->required(),
                        Textarea::make('description')
                            ->label(fn (?TradeDocument $record): string => $isNote($record) ? __('Reason') : __('Description'))
                            ->required($isNote)
                            ->rows(2)
                            ->columnSpanFull(),
                    ])
                    ->columns(['default' => 1, 'md' => 2, 'xl' => 4])
                    ->columnSpanFull(),

                Section::make(__('Lines'))
                    ->description($sale ? __('An advance is invoiced too: its VAT is due when it is received.') : null)
                    ->key('lines-section')
                    ->headerActions([TradeLinesImport::action($sale)])
                    ->schema([
                        Repeater::make('lines')
                            ->relationship()
                            ->hiddenLabel()
                            ->orderColumn('position')
                            ->table([
                                TableColumn::make(__('Item')),
                                TableColumn::make(__('Description')),
                                TableColumn::make(__('Account')),
                                TableColumn::make(__('Quantity'))->wrapHeader()->width('70px'),
                                TableColumn::make(__('Unit price'))->wrapHeader()->width('115px'),
                                TableColumn::make(__('VAT'))->wrapHeader()->width('120px'),
                                TableColumn::make(__('VAT amount'))->wrapHeader()->width('100px'),
                                ...($sale ? [] : [TableColumn::make(__('Recoverable'))->wrapHeader()->width('85px')]),
                            ])
                            // The amounts as wide as an amount; the texts share what is left.
                            ->extraAttributes(['class' => 'wk-line-columns'])
                            ->compact()
                            ->defaultItems(1)
                            ->minItems(1)
                            ->addActionLabel(__('Add line'))
                            ->schema([
                                TradeItemFields::select($sale, self::net(...)),
                                Textarea::make('description')
                                    ->label(__('Description'))
                                    ->rows(1)
                                    ->autosize()
                                    ->required(),
                                BookFields::account(__('Account'))
                                    ->default(fn (): ?int => $sale ? LedgerAccount::query()->where('system_key', 'fee_income')->value('id') : null)
                                    ->required(),
                                TextInput::make('quantity')
                                    ->label(__('Quantity'))
                                    ->numeric()
                                    ->default(1)
                                    ->minValue(0.001)
                                    ->required()
                                    ->live(onBlur: true)
                                    ->afterStateUpdated(fn (Get $get, Set $set) => BookFields::fillVat($get, $set, self::net($get))),
                                TextInput::make('unit_price')
                                    ->label(__('Unit price'))
                                    ->numeric()
                                    ->step('0.01')
                                    ->required()
                                    ->live(onBlur: true)
                                    ->afterStateUpdated(fn (Get $get, Set $set) => BookFields::fillVat($get, $set, self::net($get))),
                                BookFields::vatCode($sale, self::net(...))
                                    ->default(VatCode::STANDARD->value),
                                TextInput::make('vat')
                                    ->label(__('VAT amount'))
                                    ->numeric()
                                    ->step('0.01')
                                    ->default(0)
                                    ->live(onBlur: true)
                                    ->readOnly(fn (Get $get): bool => ! BookFields::code($get('vat_code'))->hasVat()),
                                ...($sale ? [] : [
                                    Toggle::make('vat_recoverable')
                                        ->label(__('Recoverable'))
                                        ->default(true),
                                ]),
                            ]),
                        Text::make(function (Get $get): string {
                            $lines = collect($get('lines') ?? []);
                            $net = $lines->sum(fn ($line): float => round((float) ($line['quantity'] ?? 0) * (float) ($line['unit_price'] ?? 0), 2));
                            $vat = $lines->sum(fn ($line): float => BookFields::code($line['vat_code'] ?? null)->hasVat() ? (float) ($line['vat'] ?? 0) : 0.0);
                            $added = $lines->sum(fn ($line): float => BookFields::code($line['vat_code'] ?? null) === VatCode::STANDARD ? (float) ($line['vat'] ?? 0) : 0.0);

                            return __('Before VAT: :net — VAT: :vat — total: :total', ['net' => number_format($net, 2), 'vat' => number_format($vat, 2), 'total' => number_format($net + $added, 2)])
                                .(($currency = (string) ($get('currency') ?: Currency::CODE)) === Currency::CODE ? '' : ' '.$currency.' — '.__('in dirhams: :amount', ['amount' => number_format(($net + $added) * (float) $get('rate'), 2)]));
                        })->weight('bold'),
                    ])
                    ->columnSpanFull(),
            ]);
    }

    private static function net(Get $get): float
    {
        return round((float) $get('quantity') * (float) $get('unit_price'), 2);
    }
}
