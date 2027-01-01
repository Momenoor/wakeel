<?php

namespace App\Filament\Mms\Resources\JournalVouchers\Schemas;

use App\Enums\JournalVoucherKind;
use App\Models\Company;
use App\Models\JournalVoucher;
use App\Models\LedgerAccount;
use App\Models\Party;
use App\Support\MatterSearch;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Repeater\TableColumn;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;

class JournalVoucherForm
{
    public static function configure(Schema $schema): Schema
    {
        // Asked only once a bank account is kept in another currency.
        $foreign = LedgerAccount::query()->whereNotNull('currency')->exists();

        return $schema
            ->components([
                Section::make(__('Journal voucher'))
                    ->schema([
                        Select::make('company_id')
                            ->label(__('Company'))
                            ->options(fn (): array => Company::withBooks())
                            ->default(fn (): ?int => count($open = Company::withBooks()) === 1 ? array_key_first($open) : null)
                            ->helperText(fn (): ?string => Company::withBooks() === [] ? __('Open the books of a company first (Accounting → Months and closing).') : null)
                            ->required()
                            ->disabledOn('edit'),
                        Select::make('kind')
                            ->label(__('Kind'))
                            ->options([
                                JournalVoucherKind::MANUAL->value => JournalVoucherKind::MANUAL->getLabel(),
                                JournalVoucherKind::OPENING->value => JournalVoucherKind::OPENING->getLabel(),
                            ])
                            ->default(JournalVoucherKind::MANUAL->value)
                            ->selectablePlaceholder(false)
                            ->live()
                            ->required()
                            ->disabledOn('edit'),
                        DatePicker::make('date')
                            ->label(__('Date'))
                            ->default(now())
                            ->required()
                            ->hidden(fn (Get $get): bool => self::isOpening($get)),
                        TextInput::make('reference')
                            ->label(__('Reference'))
                            ->maxLength(255),
                        Textarea::make('description')
                            ->label(__('Description'))
                            ->required()
                            ->rows(2)
                            ->columnSpanFull(),
                    ])
                    ->columns(['default' => 1, 'md' => 2, 'xl' => 4])
                    ->columnSpanFull(),

                Section::make(__('Lines'))
                    ->schema([
                        Repeater::make('lines')
                            ->relationship()
                            ->hiddenLabel()
                            ->orderColumn('position')
                            ->table([
                                TableColumn::make(__('Account')),
                                TableColumn::make(__('Description')),
                                TableColumn::make(__('Matter')),
                                TableColumn::make(__('Party')),
                                TableColumn::make(__('Debit'))->width('115px'),
                                TableColumn::make(__('Credit'))->width('115px'),
                                ...($foreign ? [TableColumn::make(__('In its currency'))->wrapHeader()->width('100px')] : []),
                            ])
                            // The amounts as wide as an amount; the texts share what is left.
                            ->extraAttributes(['class' => 'wk-line-columns'])
                            ->compact()
                            ->defaultItems(2)
                            ->minItems(1)
                            ->addActionLabel(__('Add line'))
                            ->schema([
                                Select::make('ledger_account_id')
                                    ->label(__('Account'))
                                    // One made inactive since stays named, and is refused when sent for approval.
                                    ->options(fn (): array => LedgerAccount::options(LedgerAccount::query()->postable()))
                                    ->getOptionLabelUsing(fn ($value): ?string => LedgerAccount::query()->find($value)?->label())
                                    ->searchable()
                                    ->live(condition: $foreign)
                                    ->required(),
                                Textarea::make('description')
                                    ->label(__('Description'))
                                    ->rows(1)
                                    ->autosize()
                                    ->maxLength(255),
                                Select::make('matter_id')
                                    ->label(__('Matter'))
                                    ->searchable()
                                    ->getSearchResultsUsing(fn (string $search): array => MatterSearch::options($search))
                                    ->getOptionLabelUsing(fn ($value): ?string => MatterSearch::labels([(int) $value])[(int) $value] ?? null),
                                Select::make('party_id')
                                    ->label(__('Party'))
                                    ->searchable()
                                    ->getSearchResultsUsing(fn (string $search): array => Party::query()->where('name', 'like', '%'.$search.'%')->orderBy('name')->limit(50)->pluck('name', 'id')->all())
                                    ->getOptionLabelUsing(fn ($value): ?string => Party::query()->find($value)?->name),
                                self::amount('debit', __('Debit')),
                                self::amount('credit', __('Credit')),
                                // Debit and credit are in dirhams; what a bank account in another currency got or gave, here.
                                ...($foreign ? [
                                    TextInput::make('currency_amount')
                                        ->label(__('In its currency'))
                                        ->numeric()
                                        ->step('0.01')
                                        ->minValue(0)
                                        ->formatStateUsing(fn ($state) => blank($state) ? null : abs((float) $state))
                                        ->placeholder(fn (Get $get): ?string => LedgerAccount::query()->find($get('ledger_account_id'))?->currency)
                                        ->required(fn (Get $get): bool => LedgerAccount::query()->find($get('ledger_account_id'))?->currency !== null)
                                        ->disabled(fn (Get $get): bool => LedgerAccount::query()->find($get('ledger_account_id'))?->currency === null),
                                ] : []),
                            ]),
                        Text::make(function (Get $get): string {
                            [$debit, $credit] = self::totals($get);

                            return __('Total debit: :debit — total credit: :credit', ['debit' => number_format($debit / 100, 2), 'credit' => number_format($credit / 100, 2)])
                                .($debit === $credit ? '' : ' — '.__('Difference: :amount', ['amount' => number_format(abs($debit - $credit) / 100, 2)]));
                        })
                            ->color(function (Get $get): string {
                                [$debit, $credit] = self::totals($get);

                                return $debit === $credit ? 'success' : 'danger';
                            }),
                    ])
                    ->columnSpanFull(),
            ]);
    }

    private static function amount(string $name, string $label): TextInput
    {
        return TextInput::make($name)
            ->label($label)
            ->numeric()
            ->step('0.01')
            ->minValue(0)
            ->maxValue(9999999999999)
            // An empty side reads empty, not 0.00.
            ->formatStateUsing(fn ($state) => (float) $state === 0.0 ? null : $state)
            ->live(onBlur: true);
    }

    /** @return array{int, int} in fils */
    private static function totals(Get $get): array
    {
        $lines = collect($get('lines') ?? []);
        $sum = fn (string $side): int => (int) $lines->sum(fn ($line): int => JournalVoucher::fils(is_numeric($line[$side] ?? null) ? $line[$side] : 0));

        return [$sum('debit'), $sum('credit')];
    }

    private static function isOpening(Get $get): bool
    {
        $kind = $get('kind');

        return ($kind instanceof JournalVoucherKind ? $kind : JournalVoucherKind::tryFrom((string) $kind)) === JournalVoucherKind::OPENING;
    }
}
