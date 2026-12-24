<?php

namespace App\Services\Accounting;

use App\Enums\JournalVoucherStatus;
use App\Enums\LedgerAccountType;
use App\Models\JournalLine;
use App\Models\LedgerAccount;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * What the ledger's reports read: posted vouchers of one company, from a day up to and including another. The
 * financial year is the calendar year: income and expenses start each one from nothing, those of the years before
 * counted in retained earnings — with no closing voucher to post.
 */
class LedgerReports
{
    /**
     * The accounts with entries up to $until: opening (net, a debit above zero), debits and credits of the period, and
     * the closing balance on its side.
     *
     * @return Builder<LedgerAccount>
     */
    public function trialBalance(int $companyId, string $from, string $until): Builder
    {
        $sums = $this->posted($companyId, null, $until)
            ->selectRaw($this->accountAsOf($from).' as account_key')
            ->groupBy('account_key')
            ->selectRaw('SUM(CASE WHEN journal_vouchers.date < ? THEN journal_lines.debit - journal_lines.credit ELSE 0 END) as opening', [$from])
            ->selectRaw('SUM(CASE WHEN journal_vouchers.date >= ? THEN journal_lines.debit ELSE 0 END) as period_debit', [$from])
            ->selectRaw('SUM(CASE WHEN journal_vouchers.date >= ? THEN journal_lines.credit ELSE 0 END) as period_credit', [$from])
            ->selectRaw('SUM(journal_lines.debit) - SUM(journal_lines.credit) as closing');

        $rows = LedgerAccount::query()
            ->joinSub($sums, 'sums', 'sums.account_key', '=', 'ledger_accounts.id')
            ->select('ledger_accounts.*')
            // Rounded: SQLite adds decimals as floats.
            ->selectRaw('ROUND(sums.opening, 2) as opening, ROUND(sums.period_debit, 2) as period_debit, ROUND(sums.period_credit, 2) as period_credit')
            ->selectRaw('CASE WHEN ROUND(sums.closing, 2) > 0 THEN ROUND(sums.closing, 2) ELSE 0 END as closing_debit')
            ->selectRaw('CASE WHEN ROUND(sums.closing, 2) < 0 THEN -ROUND(sums.closing, 2) ELSE 0 END as closing_credit');

        // As a table of their own: the totals under the columns add them up by name.
        return LedgerAccount::query()->fromSub($rows, 'ledger_accounts')->orderBy('ledger_accounts.code');
    }

    /**
     * The entries of an account — a group's: of every account under it — in the order of their dates, each with the
     * running balance of the period (its opening not in it: balance()).
     *
     * @param  list<int>  $accountIds
     * @return Builder<JournalLine>
     */
    public function entries(int $companyId, array $accountIds, string $from, string $until, ?int $partyId = null): Builder
    {
        $order = 'journal_vouchers.date, journal_vouchers.id, journal_lines.position, journal_lines.id';

        return JournalLine::query()
            ->join('journal_vouchers', 'journal_vouchers.id', '=', 'journal_lines.journal_voucher_id')
            ->tap(fn (Builder $query) => self::constrain($query->getQuery(), $companyId, $from, $until))
            ->whereIn('journal_lines.ledger_account_id', $accountIds)
            ->when($partyId, fn (Builder $query) => $query->where('journal_lines.party_id', $partyId))
            ->select('journal_lines.*')
            ->selectRaw("SUM(journal_lines.debit - journal_lines.credit) OVER (ORDER BY {$order} ROWS UNBOUNDED PRECEDING) as running")
            ->orderByRaw($order);
    }

    /**
     * The balance of accounts before a day, a debit above zero.
     *
     * @param  list<int>  $accountIds
     */
    public function balanceBefore(int $companyId, array $accountIds, string $day, ?int $partyId = null): float
    {
        return round((float) $this->posted($companyId, null, Carbon::parse($day)->subDay()->toDateString())
            ->whereIn(DB::raw($this->accountAsOf($day)), $accountIds)
            ->when($partyId, fn (QueryBuilder $query) => $query->where('journal_lines.party_id', $partyId))
            ->sum(DB::raw('journal_lines.debit - journal_lines.credit')), 2);
    }

    /** What a bank or cash account has at the end of a day, in the currency it is kept in. */
    public function currencyBalance(int $companyId, LedgerAccount $account, string $until): float
    {
        return round((float) $this->posted($companyId, null, $until)
            ->where('journal_lines.ledger_account_id', $account->getKey())
            ->sum(DB::raw($account->currency === null ? 'journal_lines.debit - journal_lines.credit' : 'journal_lines.currency_amount')), 2);
    }

    /** The account an entry counts in as of a day: income and expenses of the years before it, retained earnings. */
    private function accountAsOf(string $day): string
    {
        return sprintf(
            "CASE WHEN ledger_accounts.type IN ('%s', '%s') AND journal_vouchers.date < '%s' THEN %d ELSE journal_lines.ledger_account_id END",
            LedgerAccountType::INCOME->value,
            LedgerAccountType::EXPENSE->value,
            Carbon::parse($day)->startOfYear()->toDateString(),
            LedgerAccount::system(LedgerAccount::RETAINED_EARNINGS)->getKey(),
        );
    }

    private function posted(int $companyId, ?string $from, string $until): QueryBuilder
    {
        return self::constrain(
            DB::table('journal_lines')
                ->join('journal_vouchers', 'journal_vouchers.id', '=', 'journal_lines.journal_voucher_id')
                ->join('ledger_accounts', 'ledger_accounts.id', '=', 'journal_lines.ledger_account_id'),
            $companyId, $from, $until,
        );
    }

    /** The posted lines of a company's vouchers, from a day (or the first) up to and including another. */
    public static function constrain(QueryBuilder $query, int $companyId, ?string $from, string $until): QueryBuilder
    {
        return $query
            ->where('journal_vouchers.company_id', $companyId)
            ->where('journal_vouchers.status', JournalVoucherStatus::POSTED->value)
            ->when($from, fn (QueryBuilder $q) => $q->where('journal_vouchers.date', '>=', $from))
            // Before the next day: the index is used, and SQLite keeps a time with its dates.
            ->where('journal_vouchers.date', '<', Carbon::parse($until)->addDay()->toDateString());
    }
}
