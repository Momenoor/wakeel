<?php

namespace App\Filament\Mms\Resources\FixedAssets\Pages;

use App\Filament\Mms\Resources\FixedAssets\FixedAssetResource;
use App\Filament\Support\BookActions;
use App\Filament\Support\BookFields;
use App\Filament\Support\EntryTable;
use App\Models\Company;
use App\Models\FixedAsset;
use App\Models\User;
use App\Services\Accounting\FixedAssets;
use App\Support\ReportExcelAction;
use App\Support\ReportPrintAction;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Forms\Components\Select;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ManageRecords;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;

class ManageFixedAssets extends ManageRecords
{
    protected static string $resource = FixedAssetResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()->modalWidth('4xl'),
            $this->depreciateAction(),
            BookActions::more([$this->takeBackAction(), $this->compareAction(), ReportPrintAction::make(), ReportExcelAction::make()]),
        ];
    }

    public function depreciateAction(): Action
    {
        return Action::make('depreciate')
            ->label(__('Record a month\'s depreciation'))
            ->icon('heroicon-o-arrow-trending-down')
            ->color('warning')
            ->modalDescription(__('One voucher on the last day of the month. A month missed before it, or an asset entered late, is caught up in it.'))
            ->schema([
                BookFields::company(),
                Select::make('month')
                    ->label(__('Month'))
                    ->options(fn (): array => collect(range(1, 24))->mapWithKeys(fn (int $back): array => [now()->startOfMonth()->subMonths($back)->format('Y-m') => now()->startOfMonth()->subMonths($back)->format('Y-m')])->all())
                    ->default(now()->startOfMonth()->subMonth()->format('Y-m'))
                    ->selectablePlaceholder(false)
                    ->required(),
            ])
            ->authorize(fn (): bool => auth()->user()->can('depreciate', FixedAsset::class))
            ->action(fn (array $data) => BookFields::attempt(function () use ($data): void {
                $run = app(FixedAssets::class)->depreciate(Company::query()->findOrFail($data['company_id']), $data['month'], $this->user());
                Notification::make()->success()->title(__(':number posted: :amount.', ['number' => $run->voucher->number(), 'amount' => number_format((float) $run->depreciations()->sum('amount'), 2)]))->send();
            }));
    }

    public function takeBackAction(): Action
    {
        return Action::make('take_back')
            ->label(__('Take the last depreciation back'))
            ->icon('heroicon-o-arrow-uturn-left')
            ->color('danger')
            ->schema([BookFields::company()])
            ->authorize(fn (): bool => auth()->user()->can('Dispose:FixedAsset'))
            ->action(fn (array $data) => BookFields::attempt(function () use ($data): void {
                $month = app(FixedAssets::class)->takeBack(Company::query()->findOrFail($data['company_id']), $this->user());
                Notification::make()->success()->title(__('The depreciation of :month was taken back.', ['month' => $month]))->send();
            }));
    }

    /** The register and the ledger, side by side: they are to agree. */
    public function compareAction(): Action
    {
        return Action::make('compare')
            ->label(__('Compare with the ledger'))
            ->icon('heroicon-o-scale')
            ->schema(fn (): array => collect(Company::withBooks())->map(function (string $name, int $id): Section {
                $company = Company::query()->find($id);
                $missing = app(FixedAssets::class)->purchasesNotRegistered($id)->count();

                return Section::make($name)->schema([
                    EntryTable::make('accounts_'.$id, [
                        TextEntry::make('account')->label(__('Account')),
                        EntryTable::amount('register', __('Fixed assets')),
                        EntryTable::amount('ledger', __('In the books')),
                        EntryTable::amount('difference', __('Difference'))->color(fn ($state): ?string => (float) $state === 0.0 ? null : 'danger'),
                    ], ['register' => '150px', 'ledger' => '150px', 'difference' => '150px'])->state(app(FixedAssets::class)->comparison($company, now()->toDateString())->all())
                        ->placeholder(__('Nothing on either side')),
                    Text::make(__(':count purchases on these accounts are on no asset here.', ['count' => $missing]))->color('warning')->visible($missing > 0),
                ]);
            })->values()->all())
            ->modalSubmitAction(false)
            ->modalCancelActionLabel(__('Close'))
            ->modalWidth('4xl');
    }

    private function user(): User
    {
        /** @var User */
        return auth()->user();
    }
}
