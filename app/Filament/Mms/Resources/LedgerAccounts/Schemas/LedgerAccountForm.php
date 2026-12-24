<?php

namespace App\Filament\Mms\Resources\LedgerAccounts\Schemas;

use App\Enums\CashFlowClass;
use App\Enums\LedgerAccountType;
use App\Models\LedgerAccount;
use App\Support\Currency;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;

class LedgerAccountForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('code')
                    ->label(__('Code'))
                    ->required()
                    ->alphaDash()
                    ->maxLength(20)
                    ->unique(ignoreRecord: true),
                Select::make('parent_id')
                    ->label(__('Under'))
                    ->options(fn (?LedgerAccount $record): array => LedgerAccount::options(LedgerAccount::query()
                        ->where('is_group', true)
                        // Moved, it stays of its type, and never under itself.
                        ->when($record, fn ($query) => $query->where('type', $record->type->value)->whereNotIn('id', $record->withDescendantIds()))))
                    ->searchable()
                    ->live()
                    ->placeholder(__('Top of the chart')),
                TextInput::make('name')
                    ->label(__('Name in English'))
                    ->required()
                    ->maxLength(255),
                TextInput::make('name_ar')
                    ->label(__('Name in Arabic'))
                    ->extraInputAttributes(['dir' => 'rtl'])
                    ->maxLength(255),
                // Under a group, it is what the group is.
                Select::make('type')
                    ->label(__('Type'))
                    ->options(LedgerAccountType::class)
                    ->required()
                    ->visible(fn (Get $get): bool => blank($get('parent_id')))
                    ->disabled(fn (?LedgerAccount $record): bool => self::isFixed($record)),
                Toggle::make('is_group')
                    ->label(__('Group'))
                    ->helperText(__('A heading for other accounts: nothing is posted to it.'))
                    ->live()
                    ->disabled(fn (?LedgerAccount $record): bool => self::isFixed($record)),
                Toggle::make('needs_party')
                    ->label(__('Needs a party'))
                    ->helperText(__('Each entry names whose it is: a partner, an employee.'))
                    ->hidden(fn (Get $get): bool => (bool) $get('is_group')),
                Toggle::make('holds_money')
                    ->label(__('Bank or cash account'))
                    ->helperText(__('Money can be received in it and paid from it.'))
                    ->live()
                    ->hidden(fn (Get $get): bool => (bool) $get('is_group')),
                Select::make('currency')
                    ->label(__('Currency'))
                    ->options(Currency::options())
                    ->placeholder(Currency::options()[Currency::CODE])
                    ->searchable()
                    ->visible(fn (Get $get): bool => (bool) $get('holds_money') && ! $get('is_group'))
                    ->disabled(fn (?LedgerAccount $record): bool => (bool) $record?->isUsed()),
                Select::make('cash_flow')
                    ->label(__('On the cash flow statement'))
                    ->options(CashFlowClass::class)
                    ->placeholder(__('By its place in the chart'))
                    ->hidden(fn (Get $get): bool => $get('is_group') || $get('holds_money')),
                Toggle::make('is_active')
                    ->label(__('Active'))
                    ->default(true),
                Textarea::make('notes')
                    ->label(__('Notes'))
                    ->rows(2)
                    ->columnSpanFull(),
            ])
            ->columns(2);
    }

    /** Whether what it is can no longer change: it has entries or accounts under it, or Wakeel posts to it. */
    private static function isFixed(?LedgerAccount $record): bool
    {
        return $record !== null && $record->deletionBlockedReason() !== null;
    }
}
