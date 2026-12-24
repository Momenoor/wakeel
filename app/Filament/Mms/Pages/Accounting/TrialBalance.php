<?php

namespace App\Filament\Mms\Pages\Accounting;

use App\Filament\Mms\Clusters\Accounting\FinancialReports;
use App\Filament\Mms\Concerns\ReadsCompanyBooks;
use App\Models\LedgerAccount;
use App\Services\Accounting\LedgerReports;
use App\Support\ReportExcelAction;
use App\Support\ReportPrintAction;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Tables\Columns\Summarizers\Sum;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;

/** Accounting → Trial balance: every account with entries — what it opened with, what moved, what it closed with. */
class TrialBalance extends Page implements HasTable
{
    use ReadsCompanyBooks;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-scale';

    protected static ?string $cluster = FinancialReports::class;

    protected static ?int $navigationSort = 3;

    public static function getNavigationLabel(): string
    {
        return __('Trial balance');
    }

    public function getTitle(): string
    {
        return __('Trial balance');
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn () => app(LedgerReports::class)->trialBalance($this->companyId(), $this->from(), $this->until()))
            ->paginated(false)
            ->defaultKeySort(false)
            ->emptyStateHeading(__('Nothing posted yet'))
            ->columns([
                TextColumn::make('code')
                    ->label(__('Code')),
                TextColumn::make('name')
                    ->label(__('Account'))
                    ->state(fn (LedgerAccount $record): string => $record->displayName())
                    ->url(fn (LedgerAccount $record): ?string => GeneralLedger::canAccess()
                        ? GeneralLedger::getUrl(['company' => $this->companyId(), 'account' => $record->getKey(), 'from' => $this->from(), 'until' => $this->until()])
                        : null),
                TextColumn::make('type')->toggledHiddenOnPhone()
                    ->label(__('Type'))
                    ->badge(),
                ...array_map(fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->aed()
                    ->alignEnd()
                    ->summarize(Sum::make()->label(__('Total'))->aed()), ...$this->amounts()),
            ])
            ->headerActions([ReportPrintAction::make(), ReportExcelAction::make()]);
    }

    /** @return array{list<string>, list<string>} */
    private function amounts(): array
    {
        return [
            ['opening', 'period_debit', 'period_credit', 'closing_debit', 'closing_credit'],
            [__('Opening balance'), __('Debit'), __('Credit'), __('Closing debit'), __('Closing credit')],
        ];
    }
}
