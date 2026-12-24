<?php

namespace App\Filament\Mms\Resources\MoneyEntries\Pages;

use App\Enums\LetterTemplateCategories;
use App\Enums\MoneyMethod;
use App\Filament\Mms\Resources\MoneyEntries\ReceiptResource;
use App\Filament\Support\BookActions;
use App\Filament\Support\BookDesignAction;
use App\Filament\Support\BookFields;
use App\Filament\Support\CollectFields;
use App\Models\Company;
use App\Models\LedgerAccount;
use App\Models\Matter;
use App\Models\Party;
use App\Models\TradeDocument;
use App\Services\Accounting\MatterCollections;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Support\Carbon;

class ListReceipts extends ListMoneyEntries
{
    protected static string $resource = ReceiptResource::class;

    protected function getHeaderActions(): array
    {
        return [$this->collectAction(), ...parent::getHeaderActions(), BookActions::more([BookDesignAction::make(LetterTemplateCategories::RECEIPT)])];
    }

    /** Money received on a matter: its fees ticked, and one step for the collection, the invoice and the receipt. */
    private function collectAction(): Action
    {
        $company = fn (Get $get): ?Company => Company::query()->whereNotNull('books_start_on')->find($get('company_id'));

        return Action::make('collect')
            ->label(__('Collect a matter\'s fees'))
            ->icon('heroicon-o-banknotes')
            ->color('success')
            ->authorize(fn (): bool => auth()->user()->can('Post:MoneyEntry'))
            ->schema([
                Grid::make(2)->schema([
                    BookFields::company(),
                    BookFields::account(__('Received in'), fn () => LedgerAccount::query()->holdingMoney()->whereNull('currency'))->required(),
                    BookFields::amount('amount', __('Amount'))->minValue(0.01)->live(onBlur: true)->required(),
                    DatePicker::make('date')->label(__('Date'))->default(now())->required(),
                    BookFields::method(),
                    TextInput::make('reference')->label(__('Cheque or transfer number'))->maxLength(255),
                ]),
                CollectFields::matter()->required(),
                ...CollectFields::make($company, fn (Get $get): float => (float) $get('amount')),
            ])
            ->action(function (array $data, Action $action): void {
                $find = fn (string $model, string $key) => filled($data[$key] ?? null) ? $model::query()->findOrFail($data[$key]) : null;
                $entry = null;

                if (! BookFields::attempt(function () use ($data, $find, &$entry): void {
                    $entry = app(MatterCollections::class)->collect(
                        $find(Company::class, 'company_id'),
                        Matter::query()->withTrashed()->findOrFail($data['matter_id']),
                        array_map(intval(...), $data['fees'] ?? []),
                        array_map(intval(...), $data['allocations'] ?? []),
                        (float) $data['amount'],
                        $find(LedgerAccount::class, 'ledger_account_id'),
                        $data['method'] instanceof MoneyMethod ? $data['method'] : MoneyMethod::from($data['method']),
                        $data['reference'] ?? null,
                        Carbon::parse($data['date']),
                        auth()->user(),
                        $find(Party::class, 'party_id'),
                        $find(TradeDocument::class, 'settles_id'),
                    );
                }, __('Collected and posted.'))) {
                    $action->halt();
                }

                $this->redirect(ReceiptResource::urlOf($entry));
            });
    }
}
