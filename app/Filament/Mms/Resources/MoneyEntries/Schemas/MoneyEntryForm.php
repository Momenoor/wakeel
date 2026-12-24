<?php

namespace App\Filament\Mms\Resources\MoneyEntries\Schemas;

use App\Enums\MoneyEntryKind;
use App\Enums\VatCode;
use App\Filament\Support\BookFields;
use App\Models\TradeDocument;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Repeater\TableColumn;
use Filament\Forms\Components\Select;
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
        $direct = fn (Get $get): bool => blank($get('trade_document_id'));

        return $schema
            ->components([
                Section::make($kind->getLabel())
                    ->schema([
                        BookFields::company(),
                        BookFields::party($receipt ? __('Received from') : __('Paid to'), $receipt ? 'customer' : 'supplier')
                            ->live(),
                        DatePicker::make('date')->label(__('Date'))->default(now())->required(),
                        BookFields::moneyAccount($receipt ? __('Received in') : __('Paid from'))->required(),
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
                                TableColumn::make($settles)->width('22%'),
                                TableColumn::make(__('Account'))->width('20%'),
                                TableColumn::make(__('Description')),
                                TableColumn::make(__('Amount'))->width('12%'),
                                TableColumn::make(__('VAT'))->width('14%'),
                                TableColumn::make(__('VAT amount'))->width('10%'),
                                ...($receipt ? [] : [TableColumn::make(__('Recoverable'))->width('7%')]),
                            ])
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
                                    ->afterStateUpdated(function ($state, Set $set): void {
                                        if ($document = TradeDocument::query()->find($state)) {
                                            $set('net', $document->openAmount());
                                            $set('vat_code', VatCode::OUT_OF_SCOPE->value);
                                            $set('vat', 0);
                                            $set('ledger_account_id', null);
                                        }
                                    }),
                                BookFields::account(__('Account'))
                                    ->required($direct)
                                    ->disabled(fn (Get $get): bool => ! $direct($get)),
                                TextInput::make('description')
                                    ->label(__('Description'))
                                    ->maxLength(255),
                                TextInput::make('net')
                                    ->label(__('Amount'))
                                    ->numeric()
                                    ->step('0.01')
                                    ->required()
                                    ->live(onBlur: true)
                                    ->afterStateUpdated(fn (Get $get, Set $set) => BookFields::fillVat($get, $set, (float) $get('net'))),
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
