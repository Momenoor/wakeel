<?php

namespace App\Filament\Mms\Pages\Accounting;

use App\Filament\Mms\Clusters\Accounting\FinancialReports;
use App\Filament\Mms\Concerns\ReadsCompanyBooks;
use App\Models\Matter;
use App\Services\Accounting\FinancialStatements as Statements;
use App\Support\MatterSearch;
use App\Support\ReportExcelAction;
use App\Support\ReportPrintAction;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Schemas\Components\Text;
use Filament\Tables\Columns\Summarizers\Sum;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;

/** Accounting → Profit by matter: what each brought in and what was spent on it, as posted. */
class MatterProfit extends Page implements HasTable
{
    use ReadsCompanyBooks {
        reportHeaderComponents as private bookHeaderComponents;
    }

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-chart-bar';

    protected static ?string $cluster = FinancialReports::class;

    protected static ?int $navigationSort = 4;

    public static function getNavigationLabel(): string
    {
        return __('Profit by matter');
    }

    public function getTitle(): string
    {
        return __('Profit by matter');
    }

    protected function reportHeaderComponents(): array
    {
        return [
            ...$this->bookHeaderComponents(),
            Text::make(function (): string {
                $rest = app(Statements::class)->ofNoMatter($this->companyId(), $this->from(), $this->until());

                return __('Of no matter, and so not below: :income of income and :costs of costs.', ['income' => number_format($rest['income'], 2), 'costs' => number_format($rest['costs'], 2)]);
            }),
        ];
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn () => app(Statements::class)->matters($this->companyId(), $this->from(), $this->until()))
            ->defaultSort('profit', 'desc')
            ->paginationPageOptions([25, 50, 100, 'all'])
            ->emptyStateHeading(__('Nothing posted yet'))
            ->columns([
                TextColumn::make('matter')
                    ->label(__('Matter'))
                    ->state(fn (Matter $record): string => MatterSearch::label($record, short: true)),
                ...collect(['income' => __('Income'), 'costs' => __('Costs'), 'profit' => __('Profit')])
                    ->map(fn (string $label, string $name): TextColumn => TextColumn::make($name)->label($label)->aed()->alignEnd()->sortable()
                        ->summarize(Sum::make()->label(__('Total'))->aed()))->values()->all(),
            ])
            ->headerActions([ReportPrintAction::make(), ReportExcelAction::make()]);
    }
}
