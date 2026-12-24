<?php

namespace App\Filament\Mms\Resources\ExchangeRates\Pages;

use App\Filament\Mms\Resources\ExchangeRates\ExchangeRateResource;
use App\Filament\Mms\Resources\JournalVouchers\JournalVoucherResource;
use App\Filament\Support\BookFields;
use App\Models\Company;
use App\Services\Accounting\ExchangeRates;
use App\Services\Accounting\Revaluation;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ManageRecords;

class ManageExchangeRates extends ManageRecords
{
    protected static string $resource = ExchangeRateResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make(), $this->revalueAction()];
    }

    public function revalueAction(): Action
    {
        return Action::make('revalue')
            ->label(__('Count at a month\'s end'))
            ->icon('heroicon-o-arrow-path-rounded-square')
            ->color('gray')
            ->modalDescription(__('Bank accounts, what customers owe and suppliers are owed in another currency are counted at the rate of the month\'s last day, before the month is closed. The difference is an exchange gain or loss; the next day a second voucher takes it back.'))
            ->schema([
                BookFields::company(),
                Select::make('month')
                    ->label(__('Month'))
                    ->options(fn (): array => collect(range(0, 12))->mapWithKeys(fn (int $back): array => [now()->startOfMonth()->subMonths($back)->format('Y-m') => now()->startOfMonth()->subMonths($back)->format('Y-m')])->all())
                    ->default(now()->startOfMonth()->subMonth()->format('Y-m'))
                    ->selectablePlaceholder(false)
                    ->required(),
            ])
            ->authorize(fn (): bool => auth()->user()->can('Post:JournalVoucher'))
            ->visible(fn (): bool => ExchangeRates::inUse())
            ->action(function (array $data): void {
                $voucher = null;

                if (! BookFields::attempt(function () use ($data, &$voucher): void {
                    $voucher = app(Revaluation::class)->run(Company::query()->findOrFail($data['company_id']), $data['month'], auth()->user());
                })) {
                    return;
                }
                if ($voucher === null) {
                    Notification::make()->success()->title(__('The books are at that day\'s rates already.'))->send();

                    return;
                }

                $this->redirect(JournalVoucherResource::getUrl('view', ['record' => $voucher]));
            });
    }
}
