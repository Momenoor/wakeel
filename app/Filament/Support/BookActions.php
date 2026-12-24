<?php

namespace App\Filament\Support;

use App\Filament\Mms\Resources\JournalVouchers\JournalVoucherResource;
use App\Models\Company;
use App\Models\LedgerAccount;
use App\Models\MoneyEntry;
use App\Models\Party;
use App\Models\TradeDocument;
use App\Services\Accounting\ExchangeRates;
use App\Services\Accounting\Transfers;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Illuminate\Support\Carbon;

/**
 * The buttons the accounting screens share: the main step of a screen stands by itself, what is used less is under
 * "More", and a row leads to the next step of its record.
 */
final class BookActions
{
    /** Beside a screen's main buttons. @param array<Action|ActionGroup> $actions */
    public static function more(array $actions): ActionGroup
    {
        return ActionGroup::make($actions)
            ->label(__('More'))
            ->icon('heroicon-m-chevron-down')
            ->iconPosition('after')
            ->color('gray')
            ->button();
    }

    /** From one screen to the form of another: a new invoice, receipt, bill or payment, its party chosen when one is given. @param class-string $resource */
    public static function new(string $name, string $label, string $icon, string $resource): Action
    {
        return Action::make($name)
            ->label($label)
            ->icon($icon)
            ->color('gray')
            ->visible(fn (): bool => $resource::canCreate())
            ->url(fn (?Party $record = null): string => $resource::getUrl('create', $record?->exists ? ['party' => $record->getKey()] : []));
    }

    /** From a row to a step of its record's own page, its window open. @param Closure(TradeDocument|MoneyEntry): bool $when */
    public static function step(string $name, string $label, string $icon, string $resource, string $step, Closure $when): Action
    {
        return Action::make($name)
            ->label($label)
            ->icon($icon)
            ->visible(fn (TradeDocument|MoneyEntry $record): bool => $when($record))
            ->url(fn (TradeDocument|MoneyEntry $record): string => $resource::getUrl('view', ['record' => $record, 'action' => $step]));
    }

    public static function transfer(): Action
    {
        $currency = fn (string $account): Closure => fn (Get $get): string => BookFields::currencyOf($get($account));
        $crosses = fn (Get $get): bool => filled($get('from_id')) && filled($get('to_id')) && BookFields::currencyOf($get('from_id')) !== BookFields::currencyOf($get('to_id'));
        $fill = function (Get $get, Set $set) use ($crosses): void {
            $set('got', $crosses($get) ? app(ExchangeRates::class)->convert((float) $get('sent'), BookFields::currencyOf($get('from_id')), BookFields::currencyOf($get('to_id')), BookFields::day($get('date'))) : null);
        };

        return Action::make('transfer')
            ->label(__('Transfer between accounts'))
            ->icon('heroicon-o-arrows-right-left')
            ->color('gray')
            ->modalDescription(__('Between the office\'s own accounts: a cheque deposited, cash put in the bank, one currency sold for another. Posted at once.'))
            ->schema([
                BookFields::company(),
                BookFields::moneyAccount(__('From'), 'from_id')->required()->live()->afterStateUpdated($fill),
                BookFields::moneyAccount(__('To'), 'to_id')->required()->live()->afterStateUpdated($fill),
                DatePicker::make('date')->label(__('Date'))->default(now())->required()->live(onBlur: true)->afterStateUpdated($fill),
                BookFields::in(BookFields::amount('sent', __('Amount')), $currency('from_id'))->minValue(0.01)->required()->live(onBlur: true)->afterStateUpdated($fill),
                BookFields::in(BookFields::amount('got', __('Arrived in the account')), $currency('to_id'))->minValue(0.01)->required()->visible($crosses),
                TextInput::make('reference')->label(__('Cheque or transfer number'))->maxLength(255),
                TextInput::make('description')->label(__('Description'))->maxLength(200),
            ])
            ->authorize(fn (): bool => auth()->user()->can('Post:MoneyEntry'))
            ->action(function (array $data, $livewire): void {
                $voucher = null;

                if (BookFields::attempt(function () use ($data, &$voucher): void {
                    $voucher = app(Transfers::class)->record(
                        Company::query()->findOrFail($data['company_id']),
                        LedgerAccount::query()->findOrFail($data['from_id']),
                        LedgerAccount::query()->findOrFail($data['to_id']),
                        (float) $data['sent'],
                        isset($data['got']) ? (float) $data['got'] : null,
                        Carbon::parse($data['date']),
                        $data['reference'] ?? null,
                        $data['description'] ?? null,
                        auth()->user(),
                    );
                }, __('Posted.'))) {
                    $livewire->redirect(JournalVoucherResource::getUrl('view', ['record' => $voucher]));
                }
            });
    }
}
