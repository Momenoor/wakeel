<?php

namespace App\Filament\Mms\Pages\Accounting;

use App\Filament\Mms\Clusters\Accounting\FinancialReports;
use App\Filament\Mms\Concerns\ReadsCompanyBooks;
use App\Models\Company;
use App\Services\Accounting\FinancialStatements as Statements;
use App\Support\Dates;
use App\Support\ReportExcelAction;
use App\Support\ReportPrintAction;
use BackedEnum;
use Filament\Forms\Components\Select;
use Filament\Pages\Page;
use Filament\Support\Enums\FontWeight;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Support\Carbon;

/** Accounting → Financial statements: income, financial position, cash flows and changes in equity. */
class FinancialStatements extends Page implements HasTable
{
    use ReadsCompanyBooks;

    private const INCOME = 'income';

    private const POSITION = 'position';

    private const CASH_FLOW = 'cash_flow';

    private const EQUITY = 'equity';

    private const YEAR_BEFORE = 'year';

    private const PERIOD_BEFORE = 'period';

    private const NOTHING = 'none';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-document-chart-bar';

    protected static ?string $cluster = FinancialReports::class;

    protected static ?int $navigationSort = 1;

    public static function getNavigationLabel(): string
    {
        return __('Financial statements');
    }

    public function getTitle(): string
    {
        return $this->statements()[$this->statement()] ?? __('Financial statements');
    }

    /** @return array<string, string> */
    private function statements(): array
    {
        return [
            self::INCOME => __('Income statement'),
            self::POSITION => __('Balance sheet'),
            self::CASH_FLOW => __('Cash flow statement'),
            self::EQUITY => __('Changes in equity'),
        ];
    }

    protected function moreFilters(): array
    {
        return [
            Select::make('statement')->label(__('Statement'))->options($this->statements())->selectablePlaceholder(false)->live(),
            Select::make('compare')->label(__('Compared with'))
                ->options([
                    self::YEAR_BEFORE => __('The same period a year before'),
                    self::PERIOD_BEFORE => __('The period before it'),
                    self::NOTHING => __('Nothing'),
                ])
                ->selectablePlaceholder(false)
                ->visible(fn (): bool => $this->statement() !== self::EQUITY)
                ->live(),
        ];
    }

    protected function moreFiltersFromAddress(): array
    {
        return ['statement' => self::INCOME, 'compare' => self::YEAR_BEFORE];
    }

    /** The columns are others with each statement. */
    public function updatedFilters(): void
    {
        $this->resetTable();
    }

    private function statement(): string
    {
        return (string) ($this->filters['statement'] ?? self::INCOME);
    }

    /** @return list<array{0: string, 1: string}> this period, then the one it is compared with */
    private function periods(): array
    {
        [$from, $until] = [Carbon::parse($this->from()), Carbon::parse($this->until())];
        $wholeMonths = $from->day === 1 && $until->isLastOfMonth();
        $months = match ($this->filters['compare'] ?? self::YEAR_BEFORE) {
            self::YEAR_BEFORE => 12,
            // The months before it, or as many days.
            self::PERIOD_BEFORE => $wholeMonths ? (int) $from->diffInMonths($until->copy()->addDay()) : 0,
            default => null,
        };
        $before = match (true) {
            $months === null => null,
            $months === 0 => [$from->copy()->subDays((int) $from->diffInDays($until) + 1), $from->copy()->subDay()],
            default => [$from->copy()->subMonthsNoOverflow($months), $until->isLastOfMonth() ? $until->copy()->startOfMonth()->subMonths($months)->endOfMonth() : $until->copy()->subMonthsNoOverflow($months)],
        };

        return array_map(fn (array $days): array => [$days[0]->toDateString(), $days[1]->toDateString()], array_values(array_filter([[$from, $until], $before])));
    }

    protected function heading(): string
    {
        $company = Company::withBooks()[$this->companyId()] ?? null;

        return match (true) {
            $company === null => __('No company has its books open yet.'),
            $this->statement() === self::POSITION => __(':statement of :company on :date, in dirhams', ['statement' => $this->getTitle(), 'company' => $company, 'date' => Dates::date($this->until())]),
            default => __(':statement of :company from :from until :until, in dirhams', ['statement' => $this->getTitle(), 'company' => $company, 'from' => Dates::date($this->from()), 'until' => Dates::date($this->until())]),
        };
    }

    /** @return array<string, array<string, mixed>> */
    private function rows(): array
    {
        $company = Company::query()->find($this->companyId());

        if ($company === null || $this->from() > $this->until()) {
            return [];
        }

        $statements = app(Statements::class);
        $periods = $this->periods();

        $rows = match ($this->statement()) {
            self::EQUITY => $statements->equity($company, $periods[0]),
            self::POSITION => $statements->position($company, $periods),
            self::CASH_FLOW => $statements->cashFlow($company, $periods),
            default => $statements->income($company, $periods),
        };

        return collect($rows)->mapWithKeys(fn (array $row, int $key): array => ['row-'.$key => [
            ...$row,
            'amount' => $row['amounts'][0] ?? null,
            'before' => $row['amounts'][1] ?? null,
            'change' => isset($row['amounts'][0], $row['amounts'][1]) ? round($row['amounts'][0] - $row['amounts'][1], 2) : null,
        ]])->all();
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(fn (): array => $this->rows())
            ->modelLabel(__('Statement'))
            ->pluralModelLabel(__('Financial statements'))
            ->paginated(false)
            ->emptyStateHeading(__('Nothing posted yet'))
            ->columns([
                TextColumn::make('label')
                    ->label('')
                    ->wrap()
                    ->weight($this->weight(...))
                    ->extraAttributes(fn (array $record): array => ['style' => 'padding-inline-start: '.(($record['level'] ?? 0) * 1.25).'rem'])
                    ->url(fn (array $record): ?string => ($record['account_id'] ?? null) && GeneralLedger::canAccess()
                        ? GeneralLedger::getUrl(['company' => $this->companyId(), 'account' => $record['account_id'], 'from' => $this->from(), 'until' => $this->until()])
                        : null),
                ...$this->amounts(),
            ])
            ->headerActions([ReportPrintAction::make(), ReportExcelAction::make()]);
    }

    /** @return list<TextColumn> */
    private function amounts(): array
    {
        $day = fn (array $period): string => $this->statement() === self::POSITION ? Dates::date($period[1]) : Dates::date($period[0]).' – '.Dates::date($period[1]);
        $periods = $this->periods();

        $columns = match (true) {
            $this->statement() === self::EQUITY => ['opening' => __('At the start'), 'profit' => __('Profit (loss) of the period'), 'moved' => __('Paid in (taken out)'), 'closing' => __('At the end')],
            count($periods) === 1 => ['amount' => $day($periods[0])],
            default => ['amount' => $day($periods[0]), 'before' => $day($periods[1]), 'change' => __('Difference')],
        };

        return collect($columns)->map(fn (string $label, string $name): TextColumn => TextColumn::make($name)
            ->label($label)
            // A loss, or money going out, between brackets as accountants write it.
            ->formatStateUsing(fn ($state): string => (float) $state < 0 ? '('.number_format(-(float) $state, 2).')' : number_format((float) $state, 2))
            ->alignEnd()
            ->weight($this->weight(...))
            ->extraAttributes(['class' => 'tabular-nums']))->values()->all();
    }

    private function weight(array $record): ?FontWeight
    {
        return ($record['total'] ?? false) || ($record['heading'] ?? false) ? FontWeight::Bold : null;
    }
}
