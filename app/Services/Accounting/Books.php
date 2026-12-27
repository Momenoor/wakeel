<?php

namespace App\Services\Accounting;

use App\Enums\BookEntryStatus;
use App\Enums\JournalVoucherKind;
use App\Enums\PayrollRunStatus;
use App\Models\BookMonth;
use App\Models\Company;
use App\Models\JournalVoucher;
use App\Models\MoneyEntry;
use App\Models\PayrollRun;
use App\Models\TradeDocument;
use App\Models\User;
use App\Support\Dates;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * When a company's books start, and which of their months are closed. Months close in order and open again from the
 * last, so nothing behind a closed month can move. A company's row is locked while its books change, so a voucher
 * is never posted into a month as it closes.
 */
class Books
{
    /** The company, its books held by this transaction until it ends. */
    public function lock(int $companyId): Company
    {
        return Company::withTrashed()->lockForUpdate()->findOrFail($companyId);
    }

    /** The first day of its books: a month's first, and never changed once something is posted. */
    public function start(Company $company, CarbonInterface $on): void
    {
        DB::transaction(function () use ($company, $on): void {
            $this->lock((int) $company->getKey());

            if ($on->day !== 1) {
                throw new RuntimeException(__('Books start on the first day of a month.'));
            }
            if (JournalVoucher::query()->where('company_id', $company->getKey())->exists()) {
                throw new RuntimeException(__('This company already has vouchers: the start of its books cannot be changed.'));
            }

            $company->update(['books_start_on' => $on->toDateString()]);
        });
    }

    /** The day its opening balances are dated: the one before its books start. */
    public function openingDate(Company $company): Carbon
    {
        return Carbon::parse($this->startOf($company))->subDay();
    }

    /** Refuses a date nothing can be posted on. */
    public function assertOpen(Company $company, CarbonInterface $date): void
    {
        $this->startOf($company);

        if ($date->toDateString() < $company->booksOpenFrom()->toDateString()) {
            throw new RuntimeException(__('The books of this company start on :date.', ['date' => Dates::date($company->booksOpenFrom())]));
        }
        if ($this->isClosed($company, $date->format('Y-m'))) {
            throw new RuntimeException(__('The month :month is closed.', ['month' => $date->format('Y-m')]));
        }
    }

    /** What was entered to try the books is in their balances: cleared before these are relied on. */
    public function assertNoTrial(Company $company): void
    {
        if ($company->books_trial_from !== null) {
            throw new RuntimeException(__('Clear the test period first (Books → Months and closing): its entries are still in the balances.'));
        }
    }

    public function isClosed(Company $company, string $month): bool
    {
        return $this->closed($company)->where('month', $month)->exists();
    }

    /** The last month closed, YYYY-MM; null when none is. */
    public function lastClosed(Company $company): ?string
    {
        return $this->closed($company)->max('month');
    }

    /** The month to close next: the one after the last closed, or the first of the books. */
    public function nextToClose(Company $company): string
    {
        $last = $this->lastClosed($company);

        return $last === null
            ? substr($this->startOf($company), 0, 7)
            : Carbon::parse($last.'-01')->addMonth()->format('Y-m');
    }

    public function closeNext(Company $company, User $by): BookMonth
    {
        return DB::transaction(function () use ($company, $by): BookMonth {
            $company = $this->lock((int) $company->getKey());
            $month = $this->nextToClose($company);
            $after = Carbon::parse($month.'-01')->addMonth();

            if ($after->isFuture()) {
                throw new RuntimeException(__('The month :month has not ended yet.', ['month' => $month]));
            }

            $this->assertNoTrial($company);
            $waiting = $this->waiting($company, $after->copy()->subDay());

            if ($waiting > 0) {
                throw new RuntimeException(__(':count vouchers, invoices, bills, receipts or payments dated up to :month are not posted yet. Post or delete them first.', ['count' => $waiting, 'month' => $month]));
            }

            $payrolls = $this->payrollsWaiting($company, $month);

            if ($payrolls > 0) {
                throw new RuntimeException(__(':count payrolls up to :month are approved and not in the books. Post them from their pages first.', ['count' => $payrolls, 'month' => $month]));
            }
            if (app(FixedAssets::class)->isDue($company, $after->copy()->subDay())) {
                throw new RuntimeException(__('Record the depreciation of :month first (Accounting → Fixed assets).', ['month' => $month]));
            }

            return BookMonth::query()->updateOrCreate(
                ['company_id' => $company->getKey(), 'month' => $month],
                ['closed_at' => now(), 'closed_by' => $by->getKey(), 'reopened_at' => null, 'reopened_by' => null, 'reopen_reason' => null],
            );
        });
    }

    /** How many vouchers, invoices, bills, receipts and payments dated until then are not in the books yet. */
    public function waiting(Company $company, CarbonInterface $until): int
    {
        $before = Carbon::parse($until->toDateString())->addDay()->toDateString();
        $done = [BookEntryStatus::POSTED->value, BookEntryStatus::CANCELLED->value];

        return (int) collect([JournalVoucher::class, TradeDocument::class, MoneyEntry::class])
            ->sum(fn (string $model): int => $model::query()
                ->where('company_id', $company->getKey())
                ->whereNotIn('status', $done)
                ->where('date', '<', $before)
                ->count());
    }

    /** The approved payrolls of the books' months until then with no voucher in them. */
    private function payrollsWaiting(Company $company, string $month): int
    {
        return PayrollRun::query()
            ->where('company_id', $company->getKey())
            ->whereIn('status', [PayrollRunStatus::APPROVED->value, PayrollRunStatus::DISBURSED->value])
            ->where('period', '>=', substr($this->startOf($company), 0, 7))
            ->where('period', '<=', $month)
            ->whereNotIn('id', JournalVoucher::query()->posted()
                ->where('kind', JournalVoucherKind::PAYROLL->value)
                ->where('source_type', (new PayrollRun)->getMorphClass())
                ->whereDoesntHave('reversal')
                ->select('source_id'))
            ->count();
    }

    public function reopenLast(Company $company, User $by, string $reason): BookMonth
    {
        return DB::transaction(function () use ($company, $by, $reason): BookMonth {
            $company = $this->lock((int) $company->getKey());
            $month = $this->closed($company)->orderByDesc('month')->first()
                ?? throw new RuntimeException(__('No month is closed.'));

            $month->update(['closed_at' => null, 'reopened_at' => now(), 'reopened_by' => $by->getKey(), 'reopen_reason' => $reason]);

            return $month;
        });
    }

    /** Whether its opening balances are posted, and not taken back. */
    public function hasOpening(Company $company): bool
    {
        return JournalVoucher::query()->posted()
            ->where('company_id', $company->getKey())
            ->where('kind', JournalVoucherKind::OPENING->value)
            ->whereDoesntHave('reversal')
            ->exists();
    }

    private function closed(Company $company)
    {
        return BookMonth::query()->where('company_id', $company->getKey())->whereNotNull('closed_at');
    }

    private function startOf(Company $company): string
    {
        return $company->books_start_on?->toDateString()
            ?? throw new RuntimeException(__('The books of this company are not open yet.'));
    }
}
