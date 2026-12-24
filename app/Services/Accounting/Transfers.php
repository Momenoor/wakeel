<?php

namespace App\Services\Accounting;

use App\Enums\JournalVoucherKind;
use App\Models\Company;
use App\Models\JournalVoucher;
use App\Models\LedgerAccount;
use App\Models\User;
use App\Support\Currency;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Money moved between the office's own accounts: a cheque deposited, cash put in the bank, dollars sold for dirhams. */
class Transfers
{
    public function __construct(private readonly Books $books, private readonly JournalVouchers $vouchers, private readonly ExchangeRates $rates) {}

    /** @param float|null $got what arrived, when the two accounts are in different currencies */
    public function record(Company $company, LedgerAccount $from, LedgerAccount $to, float $sent, ?float $got, CarbonInterface $date, ?string $reference, ?string $description, User $by): JournalVoucher
    {
        [$sold, $bought] = [$from->currencyCode(), $to->currencyCode()];
        $got = $sold === $bought ? $sent : (float) $got;

        if (! $from->holds_money || ! $to->holds_money || $from->is($to)) {
            throw new RuntimeException(__('Choose two different bank or cash accounts.'));
        }
        if ($sent <= 0 || $got <= 0) {
            throw new RuntimeException(__('Enter what was sent and what arrived.'));
        }

        // Worth what the dirham side is; between two other currencies, the rate of the day.
        $worth = match (Currency::CODE) {
            $sold => $sent,
            $bought => $got,
            default => round($sent * ($this->rates->on($sold, $date) ?? throw new RuntimeException(__('Enter what one :currency is in dirhams.', ['currency' => $sold]))), 2),
        };
        $line = fn (LedgerAccount $account, float $amount, float $inDirhams): array => [
            'account' => (int) $account->getKey(),
            'amount' => $inDirhams,
            'description' => $description,
            ...($account->currency === null ? [] : ['currency' => $account->currency, 'currency_amount' => $amount]),
        ];

        return DB::transaction(fn (): JournalVoucher => $this->vouchers->record(
            null,
            JournalVoucherKind::TRANSFER,
            $this->books->lock((int) $company->getKey()),
            $date,
            __('From :from to :to', ['from' => $from->displayName(), 'to' => $to->displayName()]).($description ? ': '.$description : ''),
            $reference,
            [$line($to, $got, $worth), $line($from, -$sent, -$worth)],
            $by,
        ));
    }
}
