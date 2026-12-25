<?php

namespace App\Filament\Support;

use App\Enums\MoneyMethod;
use App\Enums\VatCode;
use App\Models\Company;
use App\Models\LedgerAccount;
use App\Models\Party;
use App\Services\Accounting\ExchangeRates;
use App\Support\Currency;
use App\Support\MatterSearch;
use Closure;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Illuminate\Support\Carbon;
use RuntimeException;

/** The fields the accounting module's forms share. */
final class BookFields
{
    public static function company(): Select
    {
        return Select::make('company_id')
            ->label(__('Company'))
            ->options(fn (): array => Company::withBooks())
            ->default(fn (): ?int => count($open = Company::withBooks()) === 1 ? array_key_first($open) : null)
            ->helperText(fn (): ?string => Company::withBooks() === [] ? __('Open the books of a company first (Accounting → Months and closing).') : null)
            ->required()
            ->live()
            ->disabledOn('edit');
    }

    /** A customer or a supplier: any party, or one added here. */
    public static function party(string $label, string $role, string $name = 'party_id'): Select
    {
        return Select::make($name)
            ->label($label)
            ->searchable()
            ->getSearchResultsUsing(fn (string $search): array => Party::query()->where('name', 'like', '%'.$search.'%')->orderBy('name')->limit(50)->pluck('name', 'id')->all())
            ->getOptionLabelUsing(fn ($value): ?string => Party::query()->find($value)?->name)
            ->createOptionForm([
                TextInput::make('name')->label(__('Name'))->required()->maxLength(255),
                self::trn(),
                Textarea::make('address')->label(__('Address'))->rows(2),
            ])
            ->createOptionUsing(fn (array $data): int => (int) Party::create([...$data, 'role' => ['role' => [$role]]])->getKey())
            ->createOptionAction(fn ($action) => $action->visible(fn (): bool => auth()->user()?->can('Create:Party') ?? false));
    }

    /** Whose current account a company's office shares go to. */
    public static function partner(): Select
    {
        return Select::make('partner_id')
            ->label(__('Partner'))
            ->searchable()
            ->getSearchResultsUsing(fn (string $search): array => Party::query()->where('name', 'like', '%'.$search.'%')->orderBy('name')->limit(50)->pluck('name', 'id')->all())
            ->getOptionLabelUsing(fn ($value): ?string => Party::query()->find($value)?->name);
    }

    public static function trn(): TextInput
    {
        return TextInput::make('trn')
            ->label(__('Tax registration number (TRN)'))
            ->regex('/^\d{15}$/')
            ->validationMessages(['regex' => __('A tax registration number is 15 digits.')])
            ->maxLength(15);
    }

    public static function account(string $label, ?Closure $query = null, string $name = 'ledger_account_id'): Select
    {
        return Select::make($name)
            ->label($label)
            ->options(fn (): array => LedgerAccount::options($query ? $query() : LedgerAccount::query()->postable()))
            ->getOptionLabelUsing(fn ($value): ?string => LedgerAccount::query()->find($value)?->label())
            ->searchable();
    }

    public static function moneyAccount(string $label, string $name = 'ledger_account_id'): Select
    {
        return self::account($label, fn () => LedgerAccount::query()->holdingMoney(), $name);
    }

    public static function method(): Select
    {
        return Select::make('method')
            ->label(__('Method'))
            ->options(MoneyMethod::class)
            ->default(MoneyMethod::TRANSFER->value)
            ->selectablePlaceholder(false)
            ->required();
    }

    public static function matter(): Select
    {
        return Select::make('matter_id')
            ->label(__('Matter'))
            ->searchable()
            ->getSearchResultsUsing(fn (string $search): array => MatterSearch::options($search))
            ->getOptionLabelUsing(fn ($value): ?string => MatterSearch::labels([(int) $value])[(int) $value] ?? null);
    }

    public static function amount(string $name, string $label): TextInput
    {
        return TextInput::make($name)
            ->label($label)
            ->numeric()
            ->step('0.01')
            ->maxValue(9999999999999)
            ->prefix(Currency::symbol());
    }

    /** The amount's own currency before it, instead of the dirham. */
    public static function in(TextInput $amount, Closure $currency): TextInput
    {
        return $amount->prefix(fn (Get $get) => ($code = $currency($get)) === Currency::CODE ? Currency::symbol() : $code);
    }

    /** What a document is in. The rate of its date comes with it. */
    public static function currency(): Select
    {
        return Select::make('currency')
            ->label(__('Currency'))
            ->options(Currency::options())
            ->default(Currency::CODE)
            ->selectablePlaceholder(false)
            ->searchable()
            ->required()
            ->live()
            ->afterStateUpdated(self::fillRate(...));
    }

    /** Asked only of another currency. @param (Closure(Get): string)|null $currency */
    public static function rate(?Closure $currency = null): TextInput
    {
        $currency ??= fn (Get $get): string => (string) ($get('currency') ?: Currency::CODE);

        return TextInput::make('rate')
            ->label(fn (Get $get): string => __('Dirhams for one :currency', ['currency' => $currency($get)]))
            ->helperText(__('The UAE Central Bank\'s rate on the date of supply.'))
            ->numeric()
            ->minValue(0.000001)
            ->maxValue(1000000)
            ->formatStateUsing(fn ($state): ?string => blank($state) ? null : Currency::rate($state))
            ->required()
            ->live(onBlur: true)
            ->visible(fn (Get $get): bool => $currency($get) !== Currency::CODE);
    }

    public static function fillRate(Get $get, Set $set): void
    {
        $rate = app(ExchangeRates::class)->on((string) ($get('currency') ?: Currency::CODE), self::day($get('date')));
        $set('rate', $rate === null ? null : Currency::rate($rate));
    }

    public static function day(mixed $state): Carbon
    {
        return filled($state) ? Carbon::parse($state) : today();
    }

    /** The currency of a bank or cash account chosen on a form. */
    public static function currencyOf(mixed $accountId): string
    {
        return ($accountId ? LedgerAccount::query()->find($accountId)?->currency : null) ?: Currency::CODE;
    }

    /** How VAT treats a line; the VAT beside it follows. */
    public static function vatCode(bool $sale, Closure $net): Select
    {
        return Select::make('vat_code')
            ->label(__('VAT'))
            ->options(VatCode::optionsFor($sale))
            ->selectablePlaceholder(false)
            ->required()
            ->live()
            ->afterStateUpdated(fn (Get $get, Set $set) => self::fillVat($get, $set, $net($get)));
    }

    public static function fillVat(Get $get, Set $set, float $net): void
    {
        $set('vat', self::code($get('vat_code'))->vatOn($net));
    }

    public static function code(mixed $state): VatCode
    {
        return $state instanceof VatCode ? $state : (VatCode::tryFrom((string) $state) ?? VatCode::OUT_OF_SCOPE);
    }

    /** A step of the books; what refuses it is told, in its own words. Whether it was done. */
    public static function attempt(callable $step, ?string $done = null): bool
    {
        try {
            $step();
        } catch (RuntimeException $refusal) {
            Notification::make()->danger()->title(__('Could not continue'))->body($refusal->getMessage())->persistent()->send();

            return false;
        }

        if ($done !== null) {
            Notification::make()->success()->title($done)->send();
        }

        return true;
    }
}
