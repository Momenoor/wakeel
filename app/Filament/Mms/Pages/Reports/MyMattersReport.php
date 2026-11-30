<?php

namespace App\Filament\Mms\Pages\Reports;

use App\Filament\Concerns\PrintableReport;
use App\Filament\Mms\Clusters\Reports;
use App\Filament\Mms\Resources\Matters\MatterResource;
use App\Models\Matter;
use App\Support\ReportDateRangeFilter;
use App\Support\ReportMatterColumns;
use App\Support\ReportPrintAction;
use App\Support\Sql;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Support\Enums\Width;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * An assistant's own workload and deadlines.
 *
 * Every other report answers a manager's question. This one answers the
 * assistant's: what is on my desk, what is overdue, what is in court next.
 *
 * Scoped by the signed-in user's linked Party and the assistants they administer
 * (User::ownMatterPartyIds()) and fails CLOSED — a user with neither sees nothing
 * rather than everything. That is the same trap that made MatterResource leak
 * every matter in the office when the link was missing.
 */
class MyMattersReport extends Page implements HasTable
{
    use InteractsWithTable, PrintableReport;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-briefcase';

    protected static ?string $cluster = Reports::class;

    protected static ?int $navigationSort = 0;

    public static function getNavigationLabel(): string
    {
        return __('My Matters');
    }

    public function getTitle(): string
    {
        return __('My Matters');
    }

    /**
     * Anyone with a Party link, or assistants they administer, may see their
     * own work. No extra permission is required precisely because the page can
     * only ever show the viewer's own matters.
     */
    public static function canAccess(): bool
    {
        $user = auth()->user();

        return $user !== null
            && $user->ownMatterPartyIds() !== []
            && $user->can('View:MyMattersReport');
    }

    public static function shouldRegisterNavigation(): bool
    {
        return static::canAccess();
    }

    protected function rowsQuery(): Builder
    {
        return Matter::query()
            ->with(['court', 'type', 'assistantsOnly.party'])
            ->select('matters.*')
            ->selectRaw(Sql::daysSince('matters.distributed_at').' as days_open')
            ->ofParties(auth()->user()?->ownMatterPartyIds() ?? []);
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn () => $this->rowsQuery())
            ->paginated(false)
            ->defaultSort('next_session_date', 'asc')
            ->emptyStateHeading(__('Nothing assigned to you'))
            ->emptyStateDescription(__('No matter matches these filters.'))
            ->emptyStateIcon('heroicon-o-briefcase')
            ->columns([
                ReportMatterColumns::reference(),

                ReportMatterColumns::courtAndType(),

                // Whose it is, for one who administers assistants.
                ReportMatterColumns::assistants()
                    ->visible(fn (): bool => (auth()->user()?->administeredPartyIds() ?? []) !== []),

                TextColumn::make('status')
                    ->label(__('Status'))
                    ->badge()
                    ->formatStateUsing(fn ($state) => $state?->getLabel()),

                TextColumn::make('next_session_date')
                    ->label(__('Next Session'))
                    ->date()
                    ->description(fn (Matter $record) => $record->next_session_date?->isFuture()
                        ? $record->next_session_date->diffForHumans()
                        : null)
                    ->color(fn (Matter $record) => $record->next_session_date?->isToday() ? 'danger' : null)
                    ->placeholder('—')
                    ->sortable(),

                TextColumn::make('distributed_at')->visibleFrom('md')
                    ->label(__('Assigned'))
                    ->date()
                    ->sortable(),

                TextColumn::make('days_open')->visibleFrom('md')
                    ->label(__('Days Open'))
                    // Only a matter that is still open has an age. The SQL
                    // counts from the assignment date to today regardless, so a
                    // matter closed two years ago kept climbing and sat there
                    // permanently red.
                    // getAttribute, not ->days_open: the age is a select alias
                    // added by rowsQuery(), not a column on the model.
                    ->state(fn (Matter $record) => $record->final_report_at === null
                        ? (int) $record->getAttribute('days_open')
                        : null)
                    ->placeholder('—')
                    ->badge()
                    ->color(fn ($state) => match (true) {
                        $state === null => 'gray',
                        (int) $state > 90 => 'danger',
                        (int) $state > 60 => 'warning',
                        default => 'success',
                    })
                    ->alignEnd()
                    ->sortable(),

                TextColumn::make('initial_report_at')->visibleFrom('md')
                    ->label(__('Initial Report'))
                    ->date()
                    ->placeholder(__('Not submitted'))
                    ->sortable()
                    ->toggleable(),

                TextColumn::make('final_report_at')->visibleFrom('md')
                    ->label(__('Final Report'))
                    ->date()
                    ->placeholder(__('Not submitted'))
                    ->sortable()
                    ->toggleable(),
            ])
            ->filters([
                Filter::make('open_only')
                    ->label(__('Open only'))
                    ->default()
                    ->query(fn (Builder $query) => $query->whereNull('final_report_at')),

                Filter::make('needs_initial_report')
                    ->label(__('Needs initial report'))
                    ->query(fn (Builder $query) => $query->whereNull('initial_report_at')),

                Filter::make('session_this_week')
                    ->label(__('Session within 7 days'))
                    ->query(fn (Builder $query) => $query->whereNotNull('next_session_date')
                        ->whereBetween('next_session_date', [now()->startOfDay(), now()->addDays(7)->endOfDay()])),

                ReportDateRangeFilter::make('matters.distributed_at', __('Distributed At'))->columnSpan(3),
            ])
            ->filtersLayout(FiltersLayout::AboveContent)
            ->filtersFormWidth(Width::Medium)
            ->headerActions([
                ReportPrintAction::make(),
            ])
            ->queryStringIdentifier('my_matters');
    }
}
