<?php

namespace App\Filament\Mms\Resources\MoneyEntries\Schemas;

use App\Enums\MoneyEntryKind;
use App\Enums\VatCode;
use App\Filament\Support\BookFields;
use App\Models\LedgerAccount;
use App\Models\Party;
use App\Models\TradeDocument;
use App\Services\Accounting\ExchangeRates;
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

class MoneyEntryForm
{
    public static function configure(Schema $schema, MoneyEntryKind $kind): Schema
    {
        $receipt = $kind === MoneyEntryKind::RECEIPT;
        $settles = $receipt ? __('Invoice') : __('Bill');
        // Asked only once something of the books is in another currency.
        $foreign = ExchangeRates::inUse();
        $direct = fn (Get $get): bool => blank($get('trade_document_id'));

        return $schema
            ->components([
                Section::make($kind->getLabel())
                    ->schema([
                        BookFields::company(),
                        BookFields::party($receipt ? __('Received from') : __('Paid to'), $receipt ? 'customer' : 'supplier')
                            // From a customer's or supplier's row (BookActions::new()).
                            ->default(fn (): ?int => Party::query()->whereKey(request()->integer('party'))->value('id'))
                            ->live(),
                        DatePicker::make('date')->label(__('Date'))->default(now())->required()
                            ->live(onBlur: true)
                            ->afterStateUpdated(self::fillRate(...)),
                        BookFields::moneyAccount($receipt ? __('Received in') : __('Paid from'))->required()
                            ->live()
                            ->afterStateUpdated(self::fillRate(...)),
                        BookFields::rate(fn (Get $get): string => BookFields::currencyOf($get('ledger_account_id')))
                            ->helperText(__('What the money was worth the day it moved.')),
                        BookFields::method(),
                        TextInput::make('reference')->label(__('Cheque or transfer number'))->maxLength(255),
                        BookFields::matter(),
                        TextInput::make('description')->label(__('Description'))->maxLength(1000),
                    ])
                    ->columns(['default' => 1, 'md' => 2, 'xl' => 4])
                    ->columnSpanFull(),

                Section::make(__('Lines'))
                    ->description($receipt
                        ? __('An invoice it settles, or the account it goes straight to. Received ahead of an invoice: Customer advances.')
                        : __('A bill it settles, or the expense or account it goes straight to.'))
                    ->schema([
                        Repeater::make('lines')
                            ->relationship()
                            ->hiddenLabel()
                            ->orderColumn('position')
                            ->table([
                                TableColumn::make($settles),
                                TableColumn::make(__('Account')),
                                TableColumn::make(__('Description')),
                                TableColumn::make(__('Amount'))->width('115px'),
                                ...($foreign ? [TableColumn::make(__('In the other currency'))->wrapHeader()->width('100px')] : []),
                                TableColumn::make(__('VAT'))->wrapHeader()->width('120px'),
                                TableColumn::make(__('VAT amount'))->wrapHeader()->width('100px'),
                                ...($receipt ? [] : [TableColumn::make(__('Recoverable'))->wrapHeader()->width('85px')]),
                            ])
                            // The amounts as wide as an amount; the texts share what is left.
                            ->extraAttributes(['class' => 'wk-line-columns'])
                            ->compact()
                            ->defaultItems(1)
                            ->minItems(1)
                            ->addActionLabel(__('Add line'))
                            ->schema([
                                Select::make('trade_document_id')
                                    ->label($settles)
                                    ->options(fn (Get $get): array => self::outstanding($kind, (int) $get('../../company_id'), (int) $get('../../party_id')))
                                    ->getOptionLabelUsing(fn ($value): ?string => TradeDocument::query()->find($value)?->displayNumber())
                                    ->searchable()
                                    ->live()
                                    ->afterStateUpdated(function ($state, Get $get, Set $set): void {
                                        if ($document = TradeDocument::query()->find($state)) {
                                            $open = $document->openAmount();
                                            $currency = BookFields::currencyOf($get('../../ledger_account_id'));
                                            $crosses = $document->currency !== $currency;
                                            $set('net', $crosses ? app(ExchangeRates::class)->convert($open, $document->currency, $currency, BookFields::day($get('../../date'))) : $open);
                                            $set('counter_amount', $crosses ? $open : null);
                                            $set('vat_code', VatCode::OUT_OF_SCOPE->value);
                                            $set('vat', 0);
                                            $set('ledger_account_id', null);
                                        }
                                    }),
                                BookFields::account(__('Account'))
                                    ->required($direct)
                                    ->disabled(fn (Get $get): bool => ! $direct($get)),
                                Textarea::make('description')
                                    ->label(__('Description'))
                                    ->rows(1)
                                    ->autosize()
                                    ->maxLength(255),
                                TextInput::make('net')
                                    ->label(__('Amount'))
                                    ->numeric()
                                    ->step('0.01')
                                    ->required()
                                    ->live(onBlur: true)
                                    ->afterStateUpdated(fn (Get $get, Set $set) => BookFields::fillVat($get, $set, (float) $get('net'))),
                                ...($foreign ? [
                                    TextInput::make('counter_amount')
                                        ->label(__('In the other currency'))
                                        ->numeric()
                                        ->step('0.01')
                                        ->minValue(0.01)
                                        ->placeholder(fn (Get $get): ?string => self::otherCurrency($get))
                                        ->required(fn (Get $get): bool => self::otherCurrency($get) !== null)
                                        ->disabled(fn (Get $get): bool => self::otherCurrency($get) === null),
                                ] : []),
                                BookFields::vatCode($receipt, fn (Get $get): float => (float) $get('net'))
                                    ->default(VatCode::OUT_OF_SCOPE->value)
                                    ->disabled(fn (Get $get): bool => ! $direct($get))
                                    ->dehydrated(),
                                TextInput::make('vat')
                                    ->label(__('VAT amount'))
                                    ->numeric()
                                    ->step('0.01')
                                    ->default(0)
                                    ->live(onBlur: true)
                                    ->readOnly(fn (Get $get): bool => ! BookFields::code($get('vat_code'))->hasVat()),
                                ...($receipt ? [] : [
                                    Toggle::make('vat_recoverable')->label(__('Recoverable'))->default(true),
                                ]),
                            ]),
                        Text::make(fn (Get $get): string => __('Total: :total', ['total' => number_format(collect($get('lines') ?? [])
                            ->sum(fn ($line): float => (float) ($line['net'] ?? 0) + (BookFields::code($line['vat_code'] ?? null) === VatCode::STANDARD ? (float) ($line['vat'] ?? 0) : 0.0)), 2)]))
                            ->weight('bold'),
                    ])
                    ->columnSpanFull(),
            ]);
    }

    /** That of the invoice, the bill or the bank account a line goes to, when it is not that of the money. */
    private static function otherCurrency(Get $get): ?string
    {
        $account = LedgerAccount::query()->find($get('ledger_account_id'));
        $currency = TradeDocument::query()->find($get('trade_document_id'))?->currency ?? ($account?->holds_money ? $account->currencyCode() : null);

        return $currency === null || $currency === BookFields::currencyOf($get('../../ledger_account_id')) ? null : $currency;
    }

    private static function fillRate(Get $get, Set $set): void
    {
        $rate = app(ExchangeRates::class)->on(BookFields::currencyOf($get('ledger_account_id')), BookFields::day($get('date')));
        $set('rate', $rate === null ? null : Currency::rate($rate));
    }

    /** What is still owed, of the party when one is chosen. @return array<int, string> */
    private static function outstanding(MoneyEntryKind $kind, int $companyId, int $partyId): array
    {
        return TradeDocument::query()
            ->outstanding($kind->settles())
            ->where('trade_documents.company_id', $companyId)
            ->when($partyId, fn ($query) => $query->where('trade_documents.party_id', $partyId))
            ->withOpen()
            ->with('party')
            ->orderBy('trade_documents.date')
            ->limit(300)
            ->get()
            ->mapWithKeys(fn (TradeDocument $document): array => [$document->getKey() => $document->optionLabel((float) $document->open)])
            ->all();
    }
}
