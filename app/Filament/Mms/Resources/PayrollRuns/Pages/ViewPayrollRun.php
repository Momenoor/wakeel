<?php

namespace App\Filament\Mms\Resources\PayrollRuns\Pages;

use App\Enums\JournalVoucherKind;
use App\Enums\PayrollRunStatus;
use App\Filament\Mms\Concerns\RefreshesPayrollData;
use App\Filament\Mms\Resources\PayrollRuns\PayrollRunResource;
use App\Filament\Support\BookFields;
use App\Filament\Support\JournalVoucherEntries;
use App\Models\FlightTicket;
use App\Models\LedgerAccount;
use App\Models\PayrollRun;
use App\Services\Accounting\PayrollBooks;
use App\Services\MMS\FlightTicketService;
use App\Services\MMS\PayrollJournalVoucherService;
use App\Services\MMS\PayrollRunService;
use App\Services\MMS\PayrollService;
use App\Support\Currency;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\DatePicker;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Components\Component;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use LogicException;
use Throwable;

class ViewPayrollRun extends ViewRecord
{
    use RefreshesPayrollData;

    protected static string $resource = PayrollRunResource::class;

    protected function getHeaderActions(): array
    {
        return [
            $this->generateAction(),
            $this->flightTicketsAction(),
            $this->submitAction(),
            $this->hrApproveAction(),
            $this->financeApproveAction(),
            $this->disburseAction(),
            $this->postToBooksAction(),
            $this->payFromBankAction(),
            $this->journalVoucherAction(),
            $this->printJournalVoucherAction(),
            $this->printSalaryAuthorizationFormAction(),
            $this->returnToDraftAction(),
        ];
    }

    /**
     * The run this page is showing.
     *
     * getRecord() is declared as a bare Model, so the narrowing happens once
     * here rather than at each of the seven actions below.
     */
    private function run(): PayrollRun
    {
        $record = $this->getRecord();

        if (! $record instanceof PayrollRun) {
            throw new LogicException('This page only shows a payroll run.');
        }

        return $record;
    }

    private function generateAction(): Action
    {
        return Action::make('generate')
            ->label(__('Generate Payslips'))
            ->icon('heroicon-o-calculator')
            ->color('primary')
            ->requiresConfirmation()
            ->modalDescription(__('Rebuilds every payslip from current salaries, approved leave and loan schedules. Hand-entered incentives and deductions are kept.'))
            ->authorize('generate')
            ->visible(fn (): bool => $this->run()->isEditable())
            ->action(function (): void {
                $service = app(PayrollService::class);

                $payslips = $service->generate($this->run());
                $this->hasPayslips = null;
                $skipped = $service->skippedEmployees($this->run());

                // Who was left out, and why. An employee marked as staff but
                // with no profile or no basic salary is skipped silently by the
                // engine, and a run that quietly omits someone looks identical
                // to a correct one until payday.
                $body = __(':count employees included.', ['count' => $payslips->count()]);

                if ($skipped->isNotEmpty()) {
                    $body .= ' '.__(':count skipped:', ['count' => $skipped->count()]).' '
                        .$skipped->map(fn (array $row): string => $row['party']->name.' — '.$row['reason'])
                            ->implode('; ');
                }

                // An incentive month closing inside this payroll month that pays
                // nobody is far more likely to be an unfinalised draft than a
                // month in which nobody earned anything — so say which.
                $pending = $service->pendingIncentiveCalculations($this->run());

                if ($pending->isNotEmpty()) {
                    $body .= ' '.__('Incentives were not included: :names ends in this period but is not finalised.', [
                        'names' => $pending->pluck('name')->implode(', '),
                    ]);
                }

                // Tickets waiting to be paid: say so, so the run can take them.
                $dueTickets = FlightTicket::query()->due()->count();

                if ($dueTickets > 0) {
                    $body .= ' '.__(':count flight tickets are due — use Flight Tickets to add them to this run.', ['count' => $dueTickets]);
                }

                $clean = $skipped->isEmpty() && $pending->isEmpty() && $dueTickets === 0;

                Notification::make()
                    ->{$clean ? 'success' : 'warning'}()
                    ->title(__('Payslips generated'))
                    ->body($body)
                    ->persistent()
                    ->send();

                $this->dispatchPayrollDataUpdated();
            });
    }

    /**
     * Which due flight tickets this run pays. Ticked ones go on their
     * employees' payslips (the payslips are rebuilt), and are paid when the
     * run is disbursed; unticking one takes it back out.
     */
    private function flightTicketsAction(): Action
    {
        return Action::make('flight_tickets')
            ->label(fn (): string => __('Flight Tickets').' ('.FlightTicket::where('payroll_run_id', $this->run()->getKey())->count().')')
            ->icon('heroicon-o-paper-airplane')
            ->color(fn (): string => FlightTicket::query()->due()->exists() ? 'warning' : 'gray')
            ->authorize('generate')
            ->visible(fn (): bool => $this->run()->isEditable()
                && app(FlightTicketService::class)->availableFor($this->run())->isNotEmpty())
            ->modalHeading(__('Flight tickets to pay in this run'))
            ->modalDescription(__('Ticked tickets are added to the employees\' payslips and marked paid when the run is disbursed.'))
            ->fillForm(fn (): array => [
                'tickets' => app(FlightTicketService::class)->availableFor($this->run())->pluck('id')->all(),
            ])
            ->schema([
                CheckboxList::make('tickets')
                    ->hiddenLabel()
                    ->options(fn (): array => app(FlightTicketService::class)->availableFor($this->run())
                        ->mapWithKeys(fn (FlightTicket $ticket): array => [$ticket->getKey() => self::ticketOptionLabel($ticket)])
                        ->all())
                    ->allowHtml()
                    ->bulkToggleable()
                    ->columns(1),
            ])
            ->action(function (array $data): void {
                $service = app(FlightTicketService::class);

                try {
                    $service->setForRun($this->run(), array_map('intval', $data['tickets'] ?? []));
                } catch (Throwable $exception) {
                    Notification::make()->danger()->title(__('Could not continue'))->body($exception->getMessage())->send();

                    return;
                }

                // Rebuilt so the payslips carry exactly the chosen tickets.
                if ($this->hasPayslips()) {
                    app(PayrollService::class)->generate($this->run());
                    $this->hasPayslips = null;
                }

                Notification::make()
                    ->success()
                    ->title(__('Flight tickets updated'))
                    ->body(__(':count flight tickets in this run.', ['count' => FlightTicket::where('payroll_run_id', $this->run()->getKey())->count()]))
                    ->send();

                $this->dispatchPayrollDataUpdated();
            });
    }

    /**
     * A ticket in the list: who, which year, how much — HTML for the Dirham
     * sign, with the name escaped.
     */
    public static function ticketOptionLabel(FlightTicket $ticket): string
    {
        return sprintf(
            '%s — %s %d%s — %s',
            e((string) $ticket->party?->name),
            e(__('Ticket')),
            $ticket->year,
            $ticket->is_prorated ? ' ('.e(__('pro-rated')).')' : '',
            Currency::format($ticket->amount),
        );
    }

    private function submitAction(): Action
    {
        return Action::make('submit_for_review')
            ->label(__('Send to HR Review'))
            ->icon('heroicon-o-paper-airplane')
            ->color('warning')
            ->requiresConfirmation()
            ->authorize('update')
            ->visible(fn (): bool => $this->run()->status === PayrollRunStatus::DRAFT)
            ->action(fn () => $this->runLadderStep(
                fn (PayrollRunService $service) => $service->submitForReview($this->run()),
                __('Sent for HR review.'),
            ));
    }

    private function hrApproveAction(): Action
    {
        return Action::make('hr_approve')
            ->label(__('HR Approve'))
            ->icon('heroicon-o-check-badge')
            ->color('success')
            ->requiresConfirmation()
            ->modalDescription(__('Confirms the days, leave and deductions are correct, and passes the run to Finance.'))
            ->authorize('hrApprove')
            ->visible(fn (): bool => $this->run()->status === PayrollRunStatus::HR_REVIEW)
            ->action(fn () => $this->runLadderStep(
                fn (PayrollRunService $service) => $service->hrApprove($this->run(), auth()->user()),
                __('Approved by HR.'),
            ));
    }

    private function financeApproveAction(): Action
    {
        return Action::make('finance_approve')
            ->label(__('Finance Approve'))
            ->icon('heroicon-o-shield-check')
            ->color('success')
            ->requiresConfirmation()
            ->modalDescription(__('Releases the run for payment.'))
            ->authorize('financeApprove')
            ->visible(fn (): bool => $this->run()->status === PayrollRunStatus::FINANCE_APPROVAL)
            ->action(function (): void {
                $this->runLadderStep(
                    fn (PayrollRunService $service) => $service->financeApprove($this->run(), auth()->user()),
                    __('Approved by Finance.'),
                );

                // The approval stands whether or not the books take it: what stops them is told, and can be posted after.
                if ($this->run()->status === PayrollRunStatus::APPROVED && $this->booksWait()) {
                    BookFields::attempt(fn () => app(PayrollBooks::class)->post($this->run(), auth()->user()), __('Posted to the books.'));
                }
            });
    }

    private function disburseAction(): Action
    {
        return Action::make('disburse')
            ->label(__('Mark Disbursed'))
            ->icon('heroicon-o-banknotes')
            ->color('success')
            ->requiresConfirmation()
            ->modalDescription(__('Records that the transfers went out. Gratuity accruals are booked, fully recovered loans are closed and the run\'s flight tickets are marked paid. This cannot be undone.'))
            ->authorize('disburse')
            ->visible(fn (): bool => $this->run()->status === PayrollRunStatus::APPROVED)
            ->schema(fn (): array => $this->inBooks() ? $this->paidFromFields() : [])
            ->action(fn (array $data) => $this->runLadderStep(
                fn (PayrollRunService $service) => DB::transaction(function () use ($service, $data): void {
                    $service->disburse($this->run());
                    $this->payFrom($data);
                }),
                __('Run marked as disbursed.'),
            ));
    }

    /** Approved before the books could take it. */
    private function postToBooksAction(): Action
    {
        return Action::make('post_to_books')
            ->label(__('Post to the books'))
            ->icon('heroicon-o-book-open')
            ->color('warning')
            ->requiresConfirmation()
            ->modalDescription(__('The month\'s cost and what is owed to the staff, dated the last day of the month.'))
            ->authorize(fn (): bool => auth()->user()->can('Post:JournalVoucher'))
            ->visible(fn (): bool => in_array($this->run()->status, [PayrollRunStatus::APPROVED, PayrollRunStatus::DISBURSED], true) && $this->booksWait())
            ->action(fn () => BookFields::attempt(fn () => app(PayrollBooks::class)->post($this->run(), auth()->user()), __('Posted to the books.')));
    }

    private function payFromBankAction(): Action
    {
        return Action::make('pay_from_bank')
            ->label(__('Enter its payment in the books'))
            ->icon('heroicon-o-banknotes')
            ->color('warning')
            ->schema(fn (): array => $this->paidFromFields())
            ->authorize(fn (): bool => auth()->user()->can('Post:JournalVoucher'))
            ->visible(fn (): bool => $this->run()->status === PayrollRunStatus::DISBURSED && $this->inBooks()
                && app(PayrollBooks::class)->voucherOf($this->run(), JournalVoucherKind::PAYROLL_PAYMENT) === null)
            ->action(fn (array $data) => BookFields::attempt(fn () => $this->payFrom($data), __('Posted to the books.')));
    }

    /** @return array<Component> */
    private function paidFromFields(): array
    {
        return [
            BookFields::account(__('Paid from'), fn () => LedgerAccount::query()->holdingMoney()->whereNull('currency'))->required(),
            DatePicker::make('date')->label(__('Date'))->default(now())->required(),
        ];
    }

    /** @param array<string, mixed> $data */
    private function payFrom(array $data): void
    {
        if (filled($data['ledger_account_id'] ?? null)) {
            app(PayrollBooks::class)->pay($this->run(), LedgerAccount::query()->findOrFail($data['ledger_account_id']), Carbon::parse($data['date']), auth()->user());
        }
    }

    private function inBooks(): bool
    {
        return config('modules.mms_accounting', true) && app(PayrollBooks::class)->voucherOf($this->run()) !== null;
    }

    /** Whether it belongs in the books and is not in them. */
    private function booksWait(): bool
    {
        return config('modules.mms_accounting', true) && app(PayrollBooks::class)->concerns($this->run()) && ! $this->inBooks();
    }

    private function returnToDraftAction(): Action
    {
        return Action::make('return_to_draft')
            ->label(__('Return to Draft'))
            ->icon('heroicon-o-arrow-uturn-left')
            ->color('gray')
            ->requiresConfirmation()
            ->modalDescription(__('Clears the approvals so the figures can be corrected. Approvals cannot carry across a recalculation.'))
            ->authorize('update')
            ->visible(fn (): bool => ! in_array(
                $this->run()->status,
                [PayrollRunStatus::DRAFT, PayrollRunStatus::DISBURSED],
                true,
            ))
            ->action(fn () => $this->runLadderStep(
                fn (PayrollRunService $service) => $service->returnToDraft($this->run()),
                __('Returned to draft.'),
            ));
    }

    private function journalVoucherAction(): Action
    {
        return Action::make('journal_voucher')
            ->label(__('Journal Voucher'))
            ->icon('heroicon-o-document-text')
            ->color('gray')
            ->authorize('viewJournalVoucher')
            ->visible(fn (): bool => $this->hasPayslips())
            ->modalHeading(fn (): string => __('Journal Voucher — :period', ['period' => $this->run()->period]))
            ->schema(fn (): array => JournalVoucherEntries::voucher(app(PayrollJournalVoucherService::class)->forRun($this->run())))
            ->modalSubmitAction(false)
            ->modalCancelActionLabel(__('Close'))
            ->modalWidth('6xl');
    }

    /**
     * The same voucher as a printable sheet, in its own tab.
     *
     * The modal is for checking the figures on screen; this is what gets signed
     * and filed beside the bank transfer.
     */
    private function printJournalVoucherAction(): Action
    {
        return Action::make('print_journal_voucher')
            ->label(__('Print Voucher'))
            ->icon('heroicon-o-printer')
            ->color('gray')
            ->authorize('viewJournalVoucher')
            ->visible(fn (): bool => $this->hasPayslips())
            ->url(fn (): string => route('payroll.run.journal-voucher.print', $this->run()))
            ->openUrlInNewTab();
    }

    /**
     * The bank's own salary-upload form — a different sheet from the journal
     * voucher, carrying IBANs per employee rather than GL accounts, for
     * signing and sending straight to the exchange house.
     */
    private function printSalaryAuthorizationFormAction(): Action
    {
        return Action::make('print_salary_authorization_form')
            ->label(__('Print Salary Form'))
            ->icon('heroicon-o-printer')
            ->color('gray')
            ->authorize('viewJournalVoucher')
            ->visible(fn (): bool => $this->hasPayslips())
            ->url(fn (): string => route('payroll.run.salary-authorization-form.print', $this->run()))
            ->openUrlInNewTab();
    }

    /**
     * Run a ladder transition, turning its refusal into a notification.
     *
     * The service throws rather than returning false, so that a caller which
     * forgets to check cannot silently skip a rung. Here that exception is the
     * message the operator needs to see.
     *
     * Not named transition(): Livewire\Component already declares a public method
     * by that name, and redeclaring it privately is a fatal error.
     */
    private function runLadderStep(callable $step, string $success): void
    {
        try {
            $step(app(PayrollRunService::class));
        } catch (Throwable $exception) {
            Notification::make()
                ->danger()
                ->title(__('Could not continue'))
                ->body($exception->getMessage())
                ->send();

            return;
        }

        Notification::make()->success()->title($success)->send();

        // The status just changed, so the header actions, the summary totals and
        // the payslips table are all describing the previous state.
        $this->dispatchPayrollDataUpdated();
    }

    /**
     * Whether the run has payslips — asked by several buttons: looked up once
     * per request (a private property starts afresh on each).
     */
    private function hasPayslips(): bool
    {
        return $this->hasPayslips ??= $this->run()->payslips()->exists();
    }

    private ?bool $hasPayslips = null;
}
