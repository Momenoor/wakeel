<?php

namespace App\Services\Accounting;

use App\Enums\JournalVoucherKind;
use App\Models\Company;
use App\Models\JournalLine;
use App\Models\JournalVoucher;
use App\Models\LedgerAccount;
use App\Models\User;
use App\Support\Currency;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * At a month's end, what the office has, is owed and owes in another currency is counted at that day's rate: the
 * difference with the books is a gain or a loss. The next day a second voucher takes it back, so each receipt and
 * payment keeps its own rate. Run again for the month, it adds only what changed since.
 */
class Revaluation
{
    public function __construct(private readonly Books $books, private readonly JournalVouchers $vouchers, private readonly ExchangeRates $rates) {}

    /** Null when nothing is to be changed. @param string $month YYYY-MM */
    public function run(Company $company, string $month, User $by): ?JournalVoucher
    {
        return DB::transaction(function () use ($company, $month, $by): ?JournalVoucher {
            $company = $this->books->lock((int) $company->getKey());
            $end = Carbon::parse($month.'-01')->endOfMonth()->startOfDay();
            $this->books->assertOpen($company, $end);

            $exchange = (int) LedgerAccount::system('exchange_differences')->getKey();
            $lines = [];

            foreach ($this->balances($company, $end) as $balance) {
                $rate = $this->rates->on($balance->currency, $end)
                    ?? throw new RuntimeException(__('Enter what one :currency is in dirhams.', ['currency' => $balance->currency]));
                $difference = round((float) $balance->amount * $rate - (float) $balance->dirhams, 2);

                if ($difference === 0.0) {
                    continue;
                }

                $about = ['party' => $balance->party_id, 'description' => __(':amount at :rate', ['amount' => Currency::plain($balance->amount, $balance->currency), 'rate' => Currency::rate($rate)])];
                $lines[] = [...$about, 'account' => (int) $balance->ledger_account_id, 'amount' => $difference, 'currency' => $balance->currency, 'currency_amount' => 0.0];
                $lines[] = [...$about, 'account' => $exchange, 'amount' => -$difference];
            }

            if ($lines === []) {
                return null;
            }

            $voucher = $this->vouchers->record(null, JournalVoucherKind::REVALUATION, $company, $end, __('Exchange rates at the end of :month', ['month' => $month]), null, $lines, $by);
            $this->vouchers->reverse($voucher, $by, $end->copy()->addDay(), __('as the next month starts'));

            return $voucher;
        });
    }

    /** Money, receivables and payables in another currency; an advance is settled by work, not by money: it keeps its rate. @return iterable<object> */
    private function balances(Company $company, Carbon $end): iterable
    {
        return JournalLine::query()
            ->whereNotNull('currency')
            ->whereHas('account', fn (Builder $query) => $query->where('holds_money', true)->orWhereIn('system_key', ['receivables', 'payables']))
            ->whereHas('voucher', fn (Builder $query) => $query->posted()->where('company_id', $company->getKey())->where('date', '<', $end->copy()->addDay()->toDateString()))
            ->groupBy('ledger_account_id', 'party_id', 'currency')
            ->toBase()
            ->selectRaw('ledger_account_id, party_id, currency, SUM(currency_amount) as amount, SUM(debit - credit) as dirhams')
            ->get()
            // A bank account's entries name whom each was with: its balance is one.
            ->groupBy(fn (object $row): string => $row->ledger_account_id.'.'.$row->currency)
            ->flatMap(function ($rows) {
                $account = LedgerAccount::query()->find($rows->first()->ledger_account_id);

                return $account->holds_money
                    ? [(object) [...(array) $rows->first(), 'party_id' => null, 'amount' => round((float) $rows->sum('amount'), 2), 'dirhams' => round((float) $rows->sum('dirhams'), 2)]]
                    : $rows->all();
            });
    }
}
