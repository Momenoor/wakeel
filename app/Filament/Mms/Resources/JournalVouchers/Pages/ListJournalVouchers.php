<?php

namespace App\Filament\Mms\Resources\JournalVouchers\Pages;

use App\Filament\Mms\Resources\JournalVouchers\JournalVoucherResource;
use App\Filament\Support\BookFields;
use App\Models\Company;
use App\Models\LedgerAccount;
use App\Services\Accounting\ExchangeRates;
use App\Services\Accounting\Transfers;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Illuminate\Support\Carbon;

class ListJournalVouchers extends ListRecords
{
    protected static string $resource = JournalVoucherResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make(), $this->transferAction()];
    }

    public function transferAction(): Action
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
            ->action(function (array $data): void {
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
                    $this->redirect(JournalVoucherResource::getUrl('view', ['record' => $voucher]));
                }
            });
    }
}
