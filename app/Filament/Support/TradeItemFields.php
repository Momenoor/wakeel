<?php

namespace App\Filament\Support;

use App\Enums\VatCode;
use App\Models\LedgerAccount;
use App\Models\TradeItem;
use App\Support\Currency;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Illuminate\Validation\Rules\Unique;

/** An item sold or bought: its form, and the field that fills a line of an invoice or a bill from it. */
final class TradeItemFields
{
    /** @return list<Component> */
    public static function form(bool $sale): array
    {
        return [
            TextInput::make('name')
                ->label(__('Name'))
                ->required()
                ->maxLength(255)
                ->unique(TradeItem::class, 'name', ignoreRecord: true, modifyRuleUsing: fn (Unique $rule): Unique => $rule->where('is_sale', $sale)),
            BookFields::account(__('Account'))->required(),
            Textarea::make('description')
                ->label(__('Description on the line'))
                ->helperText(__('What the line starts with; it can be changed there. Empty: the item\'s name.'))
                ->rows(3)
                ->columnSpanFull(),
            Select::make('vat_code')
                ->label(__('VAT'))
                ->options(VatCode::optionsFor($sale))
                ->default(VatCode::STANDARD->value)
                ->selectablePlaceholder(false)
                ->required(),
            BookFields::amount('unit_price', __('Unit price'))
                ->helperText(__('Before VAT. Empty: typed on each line.')),
            ...($sale ? [] : [
                Toggle::make('vat_recoverable')->label(__('Its VAT is recoverable'))->default(true)->inline(false),
            ]),
            Toggle::make('is_active')->label(__('Active'))->default(true)->inline(false),
        ];
    }

    /** On a line. @param callable(Get): float $net */
    public static function select(bool $sale, callable $net): Select
    {
        return Select::make('trade_item_id')
            ->label(__('Item'))
            ->options(fn (?string $state): array => TradeItem::options($sale, $state))
            ->searchable()
            ->live()
            ->afterStateUpdated(fn (Get $get, Set $set, mixed $state, mixed $old) => self::fill($get, $set, $state, $old, $net))
            ->createOptionForm(fn (): array => self::form($sale))
            ->createOptionUsing(fn (array $data): int => (int) TradeItem::create([...$data, 'is_sale' => $sale])->getKey())
            ->createOptionAction(fn ($action) => $action->visible(fn (): bool => auth()->user()?->can('create', TradeItem::class) ?? false));
    }

    /** The account and the VAT are the item's; a description or a price typed by hand stays. */
    private static function fill(Get $get, Set $set, mixed $state, mixed $old, callable $net): void
    {
        $item = filled($state) ? TradeItem::query()->find($state) : null;

        if ($item === null) {
            return;
        }

        $before = filled($old) ? TradeItem::query()->find($old) : null;

        if ($item->ledger_account_id !== null && LedgerAccount::query()->postable()->whereKey($item->ledger_account_id)->exists()) {
            $set('ledger_account_id', $item->ledger_account_id);
        }
        if (blank($get('description')) || trim((string) $get('description')) === trim((string) $before?->lineDescription())) {
            $set('description', $item->lineDescription());
        }
        // The item's price is in dirhams.
        if ($item->unit_price !== null && ($get('../../currency') ?: Currency::CODE) === Currency::CODE
            && (blank($get('unit_price')) || ($before?->unit_price !== null && (float) $get('unit_price') === (float) $before->unit_price))) {
            $set('unit_price', $item->unit_price);
        }
        if ($item->vat_code !== null) {
            $set('vat_code', $item->vat_code->value);
        }
        if (! $item->is_sale) {
            $set('vat_recoverable', $item->vat_recoverable);
        }

        BookFields::fillVat($get, $set, $net($get));
    }
}
