<?php

namespace App\Filament\Mms\Resources\PayrollRuns\RelationManagers;

use App\Filament\Concerns\HasRelationManagerPermission;
use App\Filament\Mms\Concerns\RefreshesPayrollData;
use App\Filament\Support\EntryTable;
use App\Models\LoanInstallment;
use App\Models\PayrollRun;
use App\Models\Payslip;
use App\Services\MMS\PayrollService;
use App\Support\Currency;
use App\Support\ScreenPermissions;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Text;
use Filament\Support\Enums\TextSize;
use Filament\Tables\Columns\Summarizers\Sum;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use LogicException;

/**
 * The payslips in a run.
 *
 * Two figures are editable and only while the run is a draft: the monthly
 * incentive and a manual deduction. Everything else is calculated, and both
 * survive a regeneration — an accountant who types a 500 fine into the draft
 * should not lose it the next time anyone presses Generate.
 */
class PayslipsRelationManager extends RelationManager
{
    use HasRelationManagerPermission;
    use RefreshesPayrollData;

    public static function viewPermission(): string
    {
        return ScreenPermissions::PAYROLL_PAYSLIPS;
    }

    protected static string $relationship = 'payslips';

    public static function getModelLabel(): string
    {
        return __('Payslip');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Payslips');
    }

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('Payslips');
    }

    /**
     * The run these payslips belong to.
     *
     * getOwnerRecord() is declared as a bare Model; narrowing once here keeps
     * the action closures working with a real type.
     */
    private function payrollRun(): PayrollRun
    {
        $record = $this->getOwnerRecord();

        if (! $record instanceof PayrollRun) {
            throw new LogicException('This relation manager only attaches to a payroll run.');
        }

        return $record;
    }

    public function table(Table $table): Table
    {
        return $table
            // Each payslip's instalments counted with the page (the loan column's tooltip), not asked for row by row.
            ->modifyQueryUsing(fn ($query) => $query->with('party')->withCount('installments'))
            ->columns([
                TextColumn::make('party.name')
                    ->label(__('Employee'))
                    ->searchable()
                    ->sortable(),
                TextColumn::make('basic_snapshot')->toggledHiddenOnPhone()
                    ->label(__('Basic'))
                    ->aed(),
                TextColumn::make('allowances_snapshot')->toggledHiddenOnPhone()
                    ->label(__('Allowances'))
                    ->aed(),
                TextColumn::make('incentive_amount')->toggledHiddenOnPhone()
                    ->label(__('Incentive'))
                    ->aed(),
                TextColumn::make('flight_ticket_amount')->toggledHiddenOnPhone()
                    ->label(__('Flight Ticket'))
                    ->aed(),
                TextColumn::make('gross')
                    ->label(__('Gross'))
                    ->aed()
                    ->summarize(Sum::make()->label(__('Total'))->aed()),
                TextColumn::make('unpaid_days')->toggledHiddenOnPhone()
                    ->label(__('Unpaid Days'))
                    ->numeric(decimalPlaces: 1),
                TextColumn::make('unpaid_deduction')->toggledHiddenOnPhone()
                    ->label(__('Leave Deduction'))
                    ->aed(),
                TextColumn::make('loan_deduction')->toggledHiddenOnPhone()
                    ->label(__('Loan'))
                    ->aed()
                    // One figure cannot explain two concurrent advances plus an
                    // instalment carried over from a month with no payslip, and
                    // that is exactly what HR gets asked about.
                    ->action($this->loanBreakdownAction())
                    ->tooltip(fn (Payslip $record): ?string => $record->installments_count > 1
                        ? __('Click for the breakdown')
                        : null),
                TextColumn::make('manual_deduction')->toggledHiddenOnPhone()
                    ->label(__('Other Deduction'))
                    ->aed(),
                // Incentive deductions the period's incentive did not cover.
                TextColumn::make('incentive_deduction')->toggledHiddenOnPhone()
                    ->label(__('Incentive deductions'))
                    ->aed(),
                // What rounding the net pay up to the whole dirham added (runs made since it does).
                TextColumn::make('rounding')->toggledHiddenOnPhone()
                    ->label(__('Rounding'))
                    ->aed()
                    ->summarize(Sum::make()->label(__('Total'))->aed()),
                TextColumn::make('net_pay')
                    ->label(__('Net Pay'))
                    // Nothing to pay this month reads ON LEAVE, not a 0.00 to be
                    // mistaken for a missed salary; the total still adds the numbers.
                    ->formatStateUsing(fn ($state): mixed => Payslip::isOnLeavePay($state)
                        ? '<strong>'.Payslip::ON_LEAVE_LABEL.'</strong>'
                        : Currency::format($state, 2))
                    ->html()
                    ->weight('bold')
                    ->color(fn (Payslip $record): string => match (true) {
                        $record->needs_review => 'danger',
                        Payslip::isOnLeavePay($record->net_pay) => 'warning',
                        default => 'success',
                    })
                    ->summarize(Sum::make()->label(__('Total'))->aed()),
                TextColumn::make('eosg_accrued')
                    ->label(__('Gratuity Accrued'))
                    ->aed()
                    ->summarize(Sum::make()->label(__('Total'))->aed())
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('iban_snapshot')
                    ->label(__('IBAN'))
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('net_pay', 'desc')
            ->filters([
                Filter::make('needs_review')
                    ->label(__('Flagged for Review'))
                    ->query(fn ($query) => $query->where('needs_review', true)),
            ])
            ->recordActions([
                Action::make('adjust')
                    ->label(__('Adjust'))
                    ->icon('heroicon-o-pencil-square')
                    ->visible(fn (): bool => $this->payrollRun()->isEditable())
                    ->authorize(fn (): bool => auth()->user()?->can('update', $this->payrollRun()) ?? false)
                    ->fillForm(fn (Payslip $record): array => [
                        'incentive_amount' => $record->incentive_amount,
                        'manual_deduction' => $record->manual_deduction,
                        'review_note' => $record->review_note,
                    ])
                    ->schema([
                        TextInput::make('incentive_amount')->suffix(Currency::symbol())
                            ->label(Currency::label(__('Incentive (AED)')))
                            ->numeric()
                            ->minValue(0)
                            ->default(0)
                            // Imported from the finalised incentive calculation
                            // closing in this period. Changing it here marks the
                            // payslip so the next Generate keeps your figure.
                            ->helperText(__('Imported from the incentive calculation. A change here survives regeneration.')),
                        TextInput::make('manual_deduction')->suffix(Currency::symbol())
                            ->label(Currency::label(__('Other Deduction (AED)')))
                            ->numeric()
                            ->minValue(0)
                            ->default(0),
                        Textarea::make('review_note')
                            ->label(__('Note'))
                            ->rows(2),
                    ])
                    ->action(fn (Payslip $record, array $data) => $this->applyAdjustment($record, $data)),
            ])
            ->emptyStateHeading(__('No payslips yet'))
            ->emptyStateDescription(__('Generate the run to build payslips from salaries, leave and loans.'));
    }

    /**
     * The instalments behind one payslip's loan deduction.
     */
    private function loanBreakdownAction(): Action
    {
        return Action::make('loan_breakdown')
            ->label(__('Loan Breakdown'))
            ->modalHeading(fn (Payslip $record): string => __('Loan Breakdown — :employee', [
                'employee' => $record->party->name,
            ]))
            ->modalSubmitAction(false)
            ->modalCancelActionLabel(__('Close'))
            ->modalWidth('5xl')
            // Nothing was deducted, so there is nothing to open.
            ->visible(fn (Payslip $record): bool => (float) $record->loan_deduction > 0)
            ->schema(fn (Payslip $record): array => self::loanBreakdown(
                $record->installments()->with('loan')->orderBy('due_period')->get(),
                $this->payrollRun()->period,
                // What these same advances still owe once this run is paid.
                (float) LoanInstallment::query()
                    ->whereNull('payslip_id')
                    ->whereIn('employee_loan_id', $record->installments()->select('employee_loan_id'))
                    ->sum('amount'),
            ));
    }

    /**
     * Why this employee's loan deduction is the number it is.
     *
     * A payslip shows one figure for "Loan", but an employee can be repaying a
     * staff loan and a petty cash advance at the same time, and an instalment
     * missed in an earlier month is swept into the current run. One total
     * cannot explain any of that, and the question it provokes — "why was
     * 1,750 taken?" — is the one HR gets asked.
     *
     * @param  Collection<int, LoanInstallment>  $installments
     * @return list<Component>
     */
    private static function loanBreakdown(Collection $installments, string $period, float $outstanding): array
    {
        $rows = $installments->map(fn (LoanInstallment $installment): array => [
            'kind' => $installment->loan->kind->getLabel(),
            'advance' => Currency::format($installment->loan->principal),
            'seq' => __(':seq of :total', ['seq' => $installment->seq, 'total' => $installment->loan->months]),
            'due_period' => $installment->due_period,
            // An instalment carried over from a month this employee was not
            // paid in.
            'carried_over' => $installment->due_period !== $period,
            'amount' => (float) $installment->amount,
        ])->all();

        return [
            EntryTable::make('installments', [
                TextEntry::make('kind')->label(__('Type'))->weight(EntryTable::totalWeight(...)),
                TextEntry::make('advance')->label(__('Advance'))->extraAttributes(['class' => 'tabular-nums']),
                TextEntry::make('seq')->label(__('Instalment')),
                TextEntry::make('due_period')
                    ->label(__('Due Period'))
                    ->belowContent(fn (TextEntry $component): ?Text => (EntryTable::row($component)['carried_over'] ?? false)
                        ? Text::make('('.__('carried over').')')->color('warning')
                        : null),
                EntryTable::amount('amount', Currency::label(__('Amount (AED)'))),
            ])->state([...$rows, ['total' => true, 'kind' => __('Total'), 'amount' => $installments->sum(fn (LoanInstallment $installment): float => (float) $installment->amount)]]),
            $outstanding > 0
                ? Text::make(Currency::label(__('Still outstanding after this run: :amount AED', ['amount' => number_format($outstanding, 2)])))->color('gray')->size(TextSize::ExtraSmall)
                : Text::make(__('These advances are fully recovered.'))->color('success')->size(TextSize::ExtraSmall),
        ];
    }

    /**
     * Apply a hand adjustment and re-derive the totals it affects.
     *
     * Gross and net are recomputed here rather than left to the next generation,
     * so the table never shows an incentive that the net pay beside it does not
     * include.
     */
    private function applyAdjustment(Payslip $record, array $data): void
    {
        $incentive = (float) ($data['incentive_amount'] ?? 0);
        $manual = (float) ($data['manual_deduction'] ?? 0);

        $gross = round(
            (float) $record->basic_snapshot + (float) $record->allowances_snapshot + $incentive
                + (float) $record->flight_ticket_amount,
            2,
        );

        $deductions = round(
            (float) $record->unpaid_deduction + (float) $record->loan_deduction + $manual + (float) $record->incentive_deduction,
            2,
        );

        [$net, $rounding] = PayrollService::roundedUp($this->payrollRun(), round($gross - $deductions, 2));

        $record->forceFill([
            'incentive_amount' => $incentive,
            // Only a figure that actually differs counts as an override; saving
            // the modal unchanged should not freeze the imported value.
            'incentive_overridden' => $record->incentive_overridden
                || abs($incentive - (float) $record->incentive_amount) >= 0.005,
            'manual_deduction' => $manual,
            'gross' => $gross,
            'total_deductions' => $deductions,
            'rounding' => $rounding,
            'net_pay' => $net,
            'needs_review' => $net < 0,
            'review_note' => $data['review_note'] ?: ($net < 0
                ? __('Deductions exceed gross pay for this period.')
                : null),
        ])->save();

        // The run's summary totals sit on the parent page and have just moved.
        $this->dispatchPayrollDataUpdated();
    }
}
