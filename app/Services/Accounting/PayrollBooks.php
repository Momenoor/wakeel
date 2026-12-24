<?php

namespace App\Services\Accounting;

use App\Enums\JournalVoucherKind;
use App\Enums\PayrollRunStatus;
use App\Models\Company;
use App\Models\EosgClosingVoucher;
use App\Models\EosgClosingVoucherLine;
use App\Models\JournalVoucher;
use App\Models\LedgerAccount;
use App\Models\PayrollRun;
use App\Models\User;
use App\Services\MMS\PayrollJournalVoucherService;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Payroll into the books: a run's cost and what is owed to the staff once Finance approves it, its payment from the
 * bank, and each year's gratuity — the vouchers payroll prints, posted instead of copied.
 */
class PayrollBooks
{
    public function __construct(
        private readonly Books $books,
        private readonly JournalVouchers $vouchers,
        private readonly PayrollJournalVoucherService $payroll,
    ) {}

    /** Whether a run belongs in the books: its company keeps them here, and they had started. */
    public function concerns(PayrollRun $run): bool
    {
        $start = $run->company?->books_start_on;

        return $start !== null && $run->dateRange()[1]->toDateString() >= $start->toDateString();
    }

    /** Its voucher in the books — of its cost, or of its payment — that was not taken back. */
    public function voucherOf(PayrollRun $run, JournalVoucherKind $kind = JournalVoucherKind::PAYROLL): ?JournalVoucher
    {
        return JournalVoucher::query()->posted()
            ->whereMorphedTo('source', $run)
            ->where('kind', $kind->value)
            ->whereDoesntHave('reversal')
            ->first();
    }

    public function post(PayrollRun $run, User $by): JournalVoucher
    {
        return DB::transaction(function () use ($run, $by): JournalVoucher {
            $company = $this->companyOf($run);

            if (! in_array($run->fresh()->status, [PayrollRunStatus::APPROVED, PayrollRunStatus::DISBURSED], true)) {
                throw new RuntimeException(__('The payroll is posted once Finance approves it.'));
            }
            if ($this->voucherOf($run) !== null) {
                throw new RuntimeException(__('This payroll is in the books already.'));
            }

            $sheet = $this->payroll->forRun($run);
            $lines = [];

            foreach ([1 => $sheet['debits'], -1 => $sheet['credits']] as $side => $rows) {
                foreach ($rows as $row) {
                    $lines[] = [
                        'account' => $this->accountNamed($row['account']),
                        'amount' => $row['amount'] * $side,
                        'party' => $row['party_id'],
                        'description' => $row['detail'],
                    ];
                }
            }

            return $this->vouchers->record($run, JournalVoucherKind::PAYROLL, $company, $run->dateRange()[1], __('Payroll of :period', ['period' => $run->period]), $run->period, $lines, $by, $run->finance_approved_by);
        });
    }

    /** The bank's transfer to the staff, its fee with it. */
    public function pay(PayrollRun $run, LedgerAccount $account, CarbonInterface $date, User $by): JournalVoucher
    {
        return DB::transaction(function () use ($run, $account, $date, $by): JournalVoucher {
            $company = $this->companyOf($run);

            if ($run->fresh()->status !== PayrollRunStatus::DISBURSED) {
                throw new RuntimeException(__('Mark the payroll as disbursed first.'));
            }

            $cost = $this->voucherOf($run) ?? throw new RuntimeException(__('Post the payroll to the books first.'));

            if ($this->voucherOf($run, JournalVoucherKind::PAYROLL_PAYMENT) !== null) {
                throw new RuntimeException(__('The payment of this payroll is in the books already.'));
            }
            if (! $account->holds_money || $account->currency !== null) {
                throw new RuntimeException(__('Salaries are paid in dirhams: choose a dirham account.'));
            }

            $payable = (int) LedgerAccount::system('net_salary_payable')->getKey();
            $owed = round((float) $cost->lines->where('ledger_account_id', $payable)->sum(fn ($line): float => (float) $line->credit - (float) $line->debit), 2);

            return $this->vouchers->record($run, JournalVoucherKind::PAYROLL_PAYMENT, $company, $date, __('Salaries of :period paid', ['period' => $run->period]), $run->period, [
                ['account' => $payable, 'amount' => $owed],
                ['account' => (int) $account->getKey(), 'amount' => -$owed],
            ], $by, $run->finance_approved_by);
        });
    }

    /** A run sent back to draft leaves the books: on its own day, or today when that month is closed. */
    public function takeBack(PayrollRun $run): void
    {
        $voucher = $this->voucherOf($run);

        if ($voucher === null) {
            return;
        }

        $date = $this->books->isClosed($voucher->company, $voucher->date) ? today()->max($voucher->date) : $voucher->date;
        $this->vouchers->reverse($voucher, auth()->user() ?? $voucher->poster, $date, __('returned to draft'), bySource: true);
    }

    /**
     * A year's gratuity, as payroll saved it, for each company's employees on the year's last day. Generated again
     * with other figures, the voucher before is taken back and the new one posted.
     *
     * @return array{posted: list<string>, refused: list<string>} by company, in words
     */
    public function postGratuity(int $year, User $by): array
    {
        $saved = EosgClosingVoucher::query()->where('year', $year)->with('lines.party.employeeProfile')->first()
            ?? throw new RuntimeException(__('No EOSG closing voucher has been generated for :year yet.', ['year' => $year]));

        // The first year saved takes in all that was owed before it: the opening balances have that already.
        if (! EosgClosingVoucher::query()->where('year', '<', $year)->exists()) {
            throw new RuntimeException(__('Generate the voucher of :year first: what was owed until then is in the opening balances, not in this year\'s cost.', ['year' => $year - 1]));
        }

        $end = Carbon::create($year, 12, 31)->startOfDay();
        $done = ['posted' => [], 'refused' => []];

        foreach ($saved->lines->groupBy(fn (EosgClosingVoucherLine $line): int => (int) $line->party->employeeProfile?->company_id) as $companyId => $lines) {
            $company = Company::query()->find($companyId);

            if ($company?->books_start_on === null || $end->lt($company->books_start_on)) {
                $done['refused'][] = ($company?->displayName() ?? __('Employees of no company')).': '.__('The books of this company are not open yet.');

                continue;
            }

            try {
                if ($this->postGratuityOf($company, $end, $lines, $by)) {
                    $done['posted'][] = $company->displayName();
                }
            } catch (RuntimeException $refusal) {
                $done['refused'][] = $company->displayName().': '.$refusal->getMessage();
            }
        }

        return $done;
    }

    /** @param iterable<EosgClosingVoucherLine> $lines @return bool whether anything was posted */
    private function postGratuityOf(Company $company, Carbon $end, iterable $lines, User $by): bool
    {
        return DB::transaction(function () use ($company, $end, $lines, $by): bool {
            $company = $this->books->lock((int) $company->getKey());
            $expense = (int) LedgerAccount::system('eosg_expense')->getKey();
            $rows = collect($lines)->map(fn (EosgClosingVoucherLine $line): array => ['account' => $expense, 'amount' => (float) $line->amount, 'party' => (int) $line->party_id, 'description' => $line->party->name])
                ->reject(fn (array $row): bool => JournalVoucher::fils($row['amount']) === 0)->sortBy('party')->values();

            $before = JournalVoucher::query()->posted()->with('lines')
                ->where('company_id', $company->getKey())->where('kind', JournalVoucherKind::GRATUITY->value)->where('year', $end->year)
                ->whereDoesntHave('reversal')->first();
            $was = $before?->lines->where('ledger_account_id', $expense)->sortBy('party_id')->values()
                ->map(fn ($line): string => $line->party_id.':'.JournalVoucher::fils((float) $line->debit - (float) $line->credit))->all();

            if ($rows->isEmpty() || $was === $rows->map(fn (array $row): string => $row['party'].':'.JournalVoucher::fils($row['amount']))->all()) {
                return false;
            }
            if ($before !== null) {
                $this->vouchers->reverse($before, $by, $end, __('generated again'));
            }

            $this->vouchers->record(null, JournalVoucherKind::GRATUITY, $company, $end, __('End-of-service gratuity of :year', ['year' => $end->year]), (string) $end->year, [
                ...$rows->all(),
                ['account' => (int) LedgerAccount::system('eosg_provision')->getKey(), 'amount' => -round((float) $rows->sum('amount'), 2)],
            ], $by);

            return true;
        });
    }

    private function companyOf(PayrollRun $run): Company
    {
        if ($run->company_id === null) {
            throw new RuntimeException(__('This payroll is of no company: choose whose books it goes in on the run.'));
        }
        if (! $this->concerns($run)) {
            throw new RuntimeException(__('The books of this company are not open yet.'));
        }

        return $this->books->lock((int) $run->company_id);
    }

    /** Payroll names its accounts: Wakeel's own by the names they started with, another by its name in the chart. */
    private function accountNamed(string $name): int
    {
        $key = StartingChart::keyOf($name);
        $account = $key !== null
            ? LedgerAccount::system($key)
            : LedgerAccount::query()->postable()->where(fn ($query) => $query->where('name', $name)->orWhere('name_ar', $name)->orWhere('code', $name))->first();

        return (int) ($account?->getKey() ?? throw new RuntimeException(__('Payroll names the account ":account", and the chart has none by that name. Add it, or correct it in the payroll settings.', ['account' => $name])));
    }
}
