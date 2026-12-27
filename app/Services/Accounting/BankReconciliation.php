<?php

namespace App\Services\Accounting;

use App\Enums\JournalVoucherKind;
use App\Enums\MoneyEntryKind;
use App\Enums\MoneyMethod;
use App\Enums\VatCode;
use App\Models\BankMatch;
use App\Models\BankStatement;
use App\Models\BankStatementLine;
use App\Models\Company;
use App\Models\JournalLine;
use App\Models\JournalVoucher;
use App\Models\LedgerAccount;
use App\Models\Matter;
use App\Models\MoneyEntry;
use App\Models\Party;
use App\Models\TradeDocument;
use App\Models\User;
use App\Models\VatReturn;
use App\Support\Dates;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * The bank's statement against the books: each line of the bank is found in the books, or entered in them; what the
 * books have and the bank does not show yet stays uncleared. Reconciled, a statement no longer changes, nor what it
 * is matched with. All in the account's own currency.
 */
class BankReconciliation
{
    /** How many days apart an entry and the bank's line may be to be suggested as the same: a cheque takes its time. */
    private const BEFORE = 45;

    private const AFTER = 5;

    public function __construct(private readonly Books $books, private readonly MoneyEntries $money, private readonly LedgerReports $reports, private readonly MatterCollections $collections, private readonly VatReturns $vat) {}

    /**
     * A statement, to be matched.
     *
     * @param  Collection<int, array{date: Carbon, description: string, reference: string|null, amount: float}>  $lines
     */
    public function bringIn(Company $company, LedgerAccount $account, Collection $lines, ?Carbon $from, ?Carbon $until, ?float $opening, ?float $closing, User $by): BankStatement
    {
        $from ??= $lines->min('date');
        $until ??= $lines->max('date');

        if (! $account->holds_money) {
            throw new RuntimeException(__('Choose the bank or cash account.'));
        }
        if ($from === null || $until === null || $from->gt($until)) {
            throw new RuntimeException(__('Enter the first and the last day of the statement.'));
        }
        if ($opening === null || $closing === null) {
            throw new RuntimeException(__('This file has no balances: enter the balance the statement starts and ends with.'));
        }
        if ($lines->contains(fn (array $line): bool => $line['date']->lt($from) || $line['date']->gt($until))) {
            throw new RuntimeException(__('Some of its movements are outside the days given.'));
        }

        return DB::transaction(function () use ($company, $account, $lines, $from, $until, $opening, $closing, $by): BankStatement {
            $company = $this->books->lock((int) $company->getKey());

            if ($company->books_start_on === null || $from->toDateString() < $company->booksOpenFrom()->toDateString()) {
                throw new RuntimeException(__('The books of :company start on :date: a statement is from that day on.', ['company' => $company->displayName(), 'date' => $company->books_start_on ? Dates::date($company->booksOpenFrom()) : '—']));
            }
            // Of the test period, or of the books: it is cleared whole.
            if ($from->toDateString() < $company->books_start_on->toDateString() && $until->toDateString() >= $company->books_start_on->toDateString()) {
                throw new RuntimeException(__('A statement of the test period ends before :date, when the books start.', ['date' => Dates::date($company->books_start_on)]));
            }

            $last = $this->of($company, $account)->first();

            if ($last !== null && $from->toDateString() <= $last->ends_on->toDateString()) {
                throw new RuntimeException(__('The statement until :date is here already. This one starts after it.', ['date' => Dates::date($last->ends_on)]));
            }

            $statement = new BankStatement([
                'company_id' => $company->getKey(),
                'ledger_account_id' => $account->getKey(),
                'starts_on' => $from->toDateString(),
                'ends_on' => $until->toDateString(),
                'opening_balance' => $opening,
                'closing_balance' => $closing,
            ]);
            $statement->created_by = $by->getKey();
            $statement->save();

            foreach ($lines->values() as $position => $line) {
                $statement->lines()->create([...$line, 'date' => $line['date']->toDateString(), 'position' => $position]);
            }

            return $statement;
        });
    }

    /** An account's statements, the last first. @return Builder<BankStatement> */
    private function of(Company $company, LedgerAccount $account): Builder
    {
        return BankStatement::query()->where('company_id', $company->getKey())->where('ledger_account_id', $account->getKey())->orderByDesc('ends_on');
    }

    /** What an entry of the books is in the account's currency: in above zero. */
    public static function amountSql(LedgerAccount $account): string
    {
        return $account->currency === null ? '(journal_lines.debit - journal_lines.credit)' : 'journal_lines.currency_amount';
    }

    /**
     * What the books have until the statement's last day and no bank statement shows. An entry reversed before
     * either was matched is no money, and the balances the books started with are no entry.
     *
     * @return Builder<JournalLine>
     */
    public function uncleared(BankStatement $statement): Builder
    {
        $account = $statement->account;
        $amount = self::amountSql($account);
        $after = $statement->ends_on->copy()->addDay()->toDateString();
        // As it stood when this statement was reconciled: what a later one matched was uncleared then.
        $matched = fn (): QueryBuilder => DB::table('bank_match_entries')
            ->join('bank_matches', 'bank_matches.id', '=', 'bank_match_entries.bank_match_id')
            ->join('bank_statements', 'bank_statements.id', '=', 'bank_matches.bank_statement_id')
            ->where('bank_statements.ends_on', '<', $after)
            ->select('bank_match_entries.journal_line_id');
        $free = fn (Builder $voucher): Builder => $voucher->posted()->where('date', '<', $after)
            ->whereDoesntHave('lines', fn (Builder $line) => $line->where('ledger_account_id', $account->getKey())->whereIn('journal_lines.id', $matched()));

        return JournalLine::query()
            ->select('journal_lines.*')
            ->selectRaw("{$amount} as moved")
            ->join('journal_vouchers', 'journal_vouchers.id', '=', 'journal_lines.journal_voucher_id')
            ->where('journal_lines.ledger_account_id', $account->getKey())
            ->whereRaw("ROUND({$amount}, 2) != 0")
            ->whereNotIn('journal_lines.id', $matched())
            ->whereHas('voucher', fn (Builder $voucher) => $voucher->posted()
                ->where('company_id', $statement->company_id)
                ->where('date', '<', $after)
                ->where('kind', '!=', JournalVoucherKind::OPENING->value)
                ->whereDoesntHave('reversal', $free)
                ->whereDoesntHave('reverses', fn (Builder $reversed) => $free($reversed)));
    }

    /**
     * Which entry each open line of the bank most likely is: the same amount, near its date, by its number when it
     * has one. Two as likely as each other are left for the accountant.
     *
     * @return array<int, int> bank line => entry
     */
    public function suggestions(BankStatement $statement): array
    {
        $entries = $this->uncleared($statement)->with('voucher.source')->get()->keyBy('id');
        $byAmount = $entries->groupBy(fn (JournalLine $entry): int => JournalVoucher::fils($entry->getAttribute('moved')));
        $found = $taken = [];
        $open = $statement->lines()->open()->get();

        // Those named by a number first: they are the surest.
        foreach ([true, false] as $byNumber) {
            foreach ($open as $line) {
                if (isset($found[$line->getKey()])) {
                    continue;
                }

                $near = $byAmount->get(JournalVoucher::fils($line->amount), collect())
                    ->reject(fn (JournalLine $entry): bool => isset($taken[$entry->getKey()]))
                    ->filter(function (JournalLine $entry) use ($line): bool {
                        $days = (int) $entry->voucher->date->copy()->startOfDay()->diffInDays($line->date->copy()->startOfDay(), false);

                        return $days <= self::BEFORE && $days >= -self::AFTER;
                    });

                if ($byNumber) {
                    $near = $near->filter(fn (JournalLine $entry): bool => self::names($line, $entry));
                }
                if ($near->isEmpty()) {
                    continue;
                }

                $away = fn (JournalLine $entry): int => (int) abs($entry->voucher->date->copy()->startOfDay()->diffInDays($line->date->copy()->startOfDay(), false));
                $nearest = $near->min($away);
                $best = $near->filter(fn (JournalLine $entry): bool => $away($entry) === $nearest);

                if ($best->count() === 1) {
                    $found[$line->getKey()] = (int) $best->first()->getKey();
                    $taken[$best->first()->getKey()] = true;
                }
            }
        }

        return $found;
    }

    /** Whether the bank's line carries the number of the entry's cheque or transfer. */
    private static function names(BankStatementLine $line, JournalLine $entry): bool
    {
        $number = ltrim((string) preg_replace('/\D/', '', (string) ($entry->voucher->source?->getAttribute('reference') ?? $entry->voucher->reference)), '0');

        return strlen($number) >= 3 && preg_match('/(?<!\d)0*'.$number.'(?!\d)/', $line->reference.' '.$line->description) === 1;
    }

    /**
     * These lines of the bank are these entries of the books. Entries alone cancel each other.
     *
     * @param  list<int>  $lines
     * @param  list<int>  $entries
     */
    public function match(BankStatement $statement, array $lines, array $entries, User $by): BankMatch
    {
        return $this->change($statement, function (BankStatement $statement) use ($lines, $entries, $by): BankMatch {
            $shown = $statement->lines()->open()->whereKey($lines)->get();
            $booked = $this->uncleared($statement)->whereIn('journal_lines.id', $entries)->get();

            if ($booked->isEmpty() || $shown->count() !== count(array_unique($lines)) || $booked->count() !== count(array_unique($entries))) {
                throw new RuntimeException(__('One of them is matched already, or no longer there. Refresh the page.'));
            }

            $difference = round((float) $shown->sum('amount') - (float) $booked->sum('moved'), 2);

            if ($difference !== 0.0) {
                throw new RuntimeException(__('The bank has :bank and the books :books: they are to be equal.', ['bank' => number_format((float) $shown->sum('amount'), 2), 'books' => number_format((float) $booked->sum('moved'), 2)]));
            }

            $match = $statement->matches()->create(['created_by' => $by->getKey()]);
            $match->entries()->attach($booked->modelKeys());
            $statement->lines()->whereKey($shown->modelKeys())->update(['bank_match_id' => $match->getKey()]);

            return $match;
        });
    }

    /** Every suggestion taken. @return int how many */
    public function matchSuggested(BankStatement $statement, User $by): int
    {
        return DB::transaction(function () use ($statement, $by): int {
            $suggested = $this->suggestions($statement);

            foreach ($suggested as $line => $entry) {
                $this->match($statement, [$line], [$entry], $by);
            }

            return count($suggested);
        });
    }

    public function unmatch(BankStatement $statement, BankMatch $match): void
    {
        $this->change($statement, function (BankStatement $statement) use ($match): void {
            $statement->lines()->where('bank_match_id', $match->getKey())->update(['bank_match_id' => null]);
            $statement->matches()->whereKey($match->getKey())->first()?->delete();
        });
    }

    /** A cheque written before the books started: it is in the balance they started with, and is nobody's entry. */
    public function markFromBefore(BankStatement $statement, BankStatementLine $line, bool $fromBefore): void
    {
        $this->change($statement, function (BankStatement $statement) use ($line, $fromBefore): void {
            $line = $statement->lines()->findOrFail($line->getKey());

            if ($line->bank_match_id !== null) {
                throw new RuntimeException(__('Take the match back first.'));
            }
            $line->update(['from_before' => $fromBefore]);
        });
    }

    /**
     * A transaction typed in by hand, or an open one put right.
     *
     * @param  array{date: string, description: string, reference?: string|null, amount: float|string, matter_id?: int|string|null}  $data
     */
    public function write(BankStatement $statement, array $data, ?BankStatementLine $line = null): BankStatementLine
    {
        return $this->change($statement, function (BankStatement $statement) use ($data, $line): BankStatementLine {
            $day = Carbon::parse($data['date'])->toDateString();

            if ($day < $statement->starts_on->toDateString() || $day > $statement->ends_on->toDateString()) {
                throw new RuntimeException(__('Some of its movements are outside the days given.'));
            }
            if (JournalVoucher::fils($data['amount']) === 0) {
                throw new RuntimeException(__('Enter the amount.'));
            }

            $line = $line === null
                ? $statement->lines()->make(['position' => 1 + (int) $statement->lines()->max('position')])
                : $statement->lines()->open()->find($line->getKey()) ?? throw new RuntimeException(__('Take the match back first.'));
            $line->fill([
                'date' => $day,
                'description' => $data['description'],
                'reference' => ($data['reference'] ?? null) ?: null,
                'amount' => round((float) $data['amount'], 2),
                'matter_id' => ($data['matter_id'] ?? null) ?: null,
            ])->save();

            return $line;
        });
    }

    /** The matter a transaction is of; none: taken off. What is in the books already stays as it was entered. */
    public function linkMatter(BankStatement $statement, BankStatementLine $line, ?int $matterId): void
    {
        $this->change($statement, fn (BankStatement $statement) => $statement->lines()->findOrFail($line->getKey())->update(['matter_id' => $matterId]));
    }

    /**
     * Money in that a matter's client paid: collected on the fees chosen, or the collections already on the matter;
     * their invoice made if they have none, issued and settled by one receipt, and the receipt matched.
     *
     * @param  array{fees?: list<int|string>|null, allocations?: list<int|string>|null, party_id?: int|string|null, settles_id?: int|string|null}  $chosen
     */
    public function enterCollections(BankStatement $statement, BankStatementLine $line, Matter $matter, array $chosen, User $by): MoneyEntry
    {
        return $this->change($statement, function (BankStatement $statement) use ($line, $matter, $chosen, $by): MoneyEntry {
            $line = $statement->lines()->open()->find($line->getKey()) ?? throw new RuntimeException(__('One of them is matched already, or no longer there. Refresh the page.'));
            $entry = $this->collections->collect(
                $statement->company, $matter, array_map(intval(...), $chosen['fees'] ?? []), array_map(intval(...), $chosen['allocations'] ?? []),
                (float) $line->amount, $statement->account, MoneyMethod::TRANSFER, $line->reference, $line->date, $by,
                filled($chosen['party_id'] ?? null) ? Party::query()->findOrFail($chosen['party_id']) : null,
                filled($chosen['settles_id'] ?? null) ? TradeDocument::query()->findOrFail($chosen['settles_id']) : null,
            );
            $booked = $this->uncleared($statement)->where('journal_lines.journal_voucher_id', $entry->journal_voucher_id ?? 0)->get();

            if (! $entry->isPosted() || JournalVoucher::fils($booked->sum('moved')) !== JournalVoucher::fils($line->amount)) {
                throw new RuntimeException(__('The bank has :bank and the collections chosen come to :books: they are to be equal.', ['bank' => number_format((float) $line->amount, 2), 'books' => number_format((float) $booked->sum('moved'), 2)]));
            }

            $line->update(['matter_id' => $matter->getKey()]);
            $this->match($statement, [(int) $line->getKey()], $booked->modelKeys(), $by);

            return $entry;
        });
    }

    /**
     * What the bank shows and the books do not have, entered in them. Money in, and the bank's own charges, are
     * posted and matched; another payment is a draft for a manager's approval, matched once it is posted.
     *
     * @param  array{ledger_account_id?: int|string|null, trade_document_id?: int|string|null, party_id?: int|string|null, matter_id?: int|string|null, vat_code?: VatCode|null, vat?: float|string|null, description?: string|null, rate?: float|string|null}  $data
     */
    public function enter(BankStatement $statement, BankStatementLine $line, array $data, User $by): MoneyEntry
    {
        return $this->change($statement, function (BankStatement $statement) use ($line, $data, $by): MoneyEntry {
            $line = $statement->lines()->open()->find($line->getKey()) ?? throw new RuntimeException(__('One of them is matched already, or no longer there. Refresh the page.'));
            $in = (float) $line->amount > 0;
            $amount = abs((float) $line->amount);
            $matter = array_key_exists('matter_id', $data) ? $data['matter_id'] : $line->matter_id;
            $document = filled($data['trade_document_id'] ?? null) ? TradeDocument::query()->findOrFail($data['trade_document_id']) : null;
            $code = $document === null ? ($data['vat_code'] ?? VatCode::OUT_OF_SCOPE) : VatCode::OUT_OF_SCOPE;
            $vat = $document === null ? round((float) ($data['vat'] ?? 0), 2) : 0.0;

            if ($document !== null && $document->currency !== $statement->account->currencyCode()) {
                throw new RuntimeException(__(':number is in :currency: record what was received on it from its own page.', ['number' => $document->displayNumber(), 'currency' => $document->currency]));
            }

            $entry = new MoneyEntry([
                'company_id' => $statement->company_id,
                'kind' => $in ? MoneyEntryKind::RECEIPT : MoneyEntryKind::PAYMENT,
                'party_id' => $document?->party_id ?? $data['party_id'] ?? null,
                'matter_id' => $document?->matter_id ?? $matter,
                'ledger_account_id' => $statement->ledger_account_id,
                'method' => MoneyMethod::TRANSFER,
                'date' => $line->date->toDateString(),
                'reference' => $line->reference,
                'description' => mb_substr((string) (($data['description'] ?? null) ?: $line->description), 0, 255),
                'currency' => $statement->account->currencyCode(),
                'rate' => $data['rate'] ?? 1,
            ]);
            $entry->created_by = $by->getKey();
            $entry->save();
            $entry->lines()->create([
                'trade_document_id' => $document?->getKey(),
                'ledger_account_id' => $document === null ? ($data['ledger_account_id'] ?? null) : null,
                'party_id' => $document === null ? ($data['party_id'] ?? null) : null,
                'matter_id' => $document?->matter_id ?? $matter,
                // The bank shows what moved, its VAT in it; under the reverse charge the supplier took none.
                'net' => $code === VatCode::REVERSE_CHARGE ? $amount : round($amount - $vat, 2),
                'vat_code' => $code,
                'vat' => $vat,
            ]);
            $this->money->total($entry);
            $line->update(['matter_id' => $entry->matter_id]);

            $charge = ! $in && $document === null && (int) ($data['ledger_account_id'] ?? 0) === (int) LedgerAccount::system('bank_charges')->getKey();

            if (! $in && ! $charge) {
                return $entry;
            }

            $entry = $in ? $this->money->post($entry, $by) : $this->money->postTakenByBank($entry, $by);
            $booked = $this->uncleared($statement)->where('journal_lines.journal_voucher_id', $entry->journal_voucher_id)->pluck('journal_lines.id')->all();
            $this->match($statement, [(int) $line->getKey()], $booked, $by);

            return $entry;
        });
    }

    /** Whether the bank took it for itself: its charges, and not the fees or the commission of someone it paid. */
    public static function isBankCharge(BankStatementLine $line): bool
    {
        return (float) $line->amount < 0
            && preg_match('/\bcharges?\b|\b(bank|service|transfer|swift|account|maintenance) (fees?|commission)\b|(رسوم|عمولة) (ال)?(بنك|خدم|تحويل|حوال|كشف|دفتر)/iu', (string) $line->description) === 1;
    }

    /** Money out that pays a VAT return: a payment sent for approval, matched here once it is posted. */
    public function payVatReturn(BankStatement $statement, BankStatementLine $line, VatReturn $return, User $by): MoneyEntry
    {
        return $this->change($statement, function (BankStatement $statement) use ($line, $return, $by): MoneyEntry {
            $line = $statement->lines()->open()->find($line->getKey()) ?? throw new RuntimeException(__('One of them is matched already, or no longer there. Refresh the page.'));

            if ((int) $return->company_id !== (int) $statement->company_id || (float) $line->amount >= 0) {
                throw new RuntimeException(__('This return cannot be paid here.'));
            }

            return $this->vat->pay($return, $statement->account, abs((float) $line->amount), $line->date, $line->reference, $by);
        });
    }

    /**
     * How the bank's balance and the books' meet.
     *
     * @return array{bank: float, books: float, in_transit: float, outstanding: float, from_before: float, open: int, missing: float, starts: float|null}
     */
    public function summary(BankStatement $statement): array
    {
        $uncleared = $this->uncleared($statement)->get();
        $bank = (float) $statement->closing_balance;
        $books = $this->reports->currencyBalance((int) $statement->company_id, $statement->account, $statement->ends_on->toDateString());
        $in = round((float) $uncleared->filter(fn (JournalLine $entry): bool => $entry->moved > 0)->sum('moved'), 2);
        $out = round((float) $uncleared->filter(fn (JournalLine $entry): bool => $entry->moved < 0)->sum('moved'), 2);
        $open = $statement->lines()->open()->get();
        $before = $this->of($statement->company, $statement->account)->where('ends_on', '<', $statement->starts_on->toDateString())->first();

        return [
            'bank' => $bank,
            'books' => $books,
            'in_transit' => $in,
            'outstanding' => $out,
            // In the balance the books started with, and not yet shown by the bank.
            'from_before' => round($books - $in - $out - $bank + (float) $open->sum('amount'), 2),
            'open' => $open->count(),
            // What the statement's own lines lack to lead from its first balance to its last.
            'missing' => round($bank - (float) $statement->opening_balance - (float) $statement->lines()->sum('amount'), 2),
            'starts' => $before === null ? null : (float) $before->closing_balance,
        ];
    }

    /** Reconciled: every line of the bank is found in the books, and it goes on from the one before it. */
    public function close(BankStatement $statement, User $by): BankStatement
    {
        return $this->change($statement, function (BankStatement $statement) use ($by): BankStatement {
            $summary = $this->summary($statement);
            $before = $this->of($statement->company, $statement->account)->where('ends_on', '<', $statement->starts_on->toDateString())->first();
            $problems = array_filter([
                $summary['open'] > 0 ? __(':count lines of the bank are not matched yet.', ['count' => $summary['open']]) : null,
                $summary['missing'] !== 0.0 ? __('Its lines do not lead from the balance it starts with to the one it ends with: :amount is missing.', ['amount' => number_format($summary['missing'], 2)]) : null,
                $before !== null && ! $before->isClosed() ? __('Reconcile the statement until :date first.', ['date' => Dates::date($before->ends_on)]) : null,
                $summary['starts'] !== null && JournalVoucher::fils($summary['starts']) !== JournalVoucher::fils($statement->opening_balance)
                    ? __('It starts with :amount, and the one before it ends with :other.', ['amount' => number_format((float) $statement->opening_balance, 2), 'other' => number_format($summary['starts'], 2)]) : null,
            ]);

            if ($problems !== []) {
                throw new RuntimeException(implode(' ', $problems));
            }

            $statement->forceFill(['closed_at' => now(), 'closed_by' => $by->getKey()])->save();

            return $statement;
        });
    }

    /** Only an account's last: the ones after it go on from it. */
    public function reopen(BankStatement $statement): BankStatement
    {
        return DB::transaction(function () use ($statement): BankStatement {
            $this->books->lock((int) $statement->company_id);
            $statement = BankStatement::query()->findOrFail($statement->getKey());

            if ($this->of($statement->company, $statement->account)->whereNotNull('closed_at')->first()?->isNot($statement) ?? true) {
                throw new RuntimeException(__('Only the last reconciled statement of an account is opened again.'));
            }
            $statement->forceFill(['closed_at' => null, 'closed_by' => null])->save();

            return $statement;
        });
    }

    /** @template T @param callable(BankStatement): T $step @return T */
    private function change(BankStatement $statement, callable $step): mixed
    {
        return DB::transaction(function () use ($statement, $step): mixed {
            $this->books->lock((int) $statement->company_id);
            $fresh = BankStatement::query()->findOrFail($statement->getKey());

            if ($fresh->isClosed()) {
                throw new RuntimeException(__('This statement is reconciled. Open it again first.'));
            }

            return $step($fresh);
        });
    }
}
