<?php

namespace App\Services\Accounting;

use App\Enums\JournalVoucherKind;
use App\Enums\JournalVoucherStatus;
use App\Models\BankStatement;
use App\Models\Company;
use App\Models\JournalLine;
use App\Models\JournalVoucher;
use App\Models\User;
use App\Support\Dates;
use BezhanSalleh\FilamentShield\Support\Utils;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * A voucher's way into the books: prepared, sent for approval, approved by a manager — not by who prepared it — and
 * posted by the accountant, when it is numbered. The rules hold here, however it is moved: a button, a command, or
 * later the invoices and payments that post by themselves.
 */
class JournalVouchers
{
    public function __construct(private readonly Books $books) {}

    /**
     * The voucher of an invoice, bill, receipt, payment or VAT return, posted at once: whatever had to be approved was,
     * on what it is of; with no source, by who may post. Within the transaction that holds the company's books (Books::lock()).
     *
     * @param  list<array{account: int, amount: float, party?: int|null, matter?: int|null, description?: string|null, currency?: string|null, currency_amount?: float|null}>  $lines  in dirhams, a debit above zero, a credit below
     */
    public function record(?Model $source, JournalVoucherKind $kind, Company $company, CarbonInterface $date, string $description, ?string $reference, array $lines, User $by, ?int $approvedBy = null): JournalVoucher
    {
        $voucher = new JournalVoucher([
            'company_id' => $company->getKey(),
            'kind' => $kind,
            'date' => $date->toDateString(),
            'reference' => $reference,
            'description' => $description,
        ]);
        $voucher->source()->associate($source);
        $voucher->created_by = $source?->getAttribute('created_by') ?? $by->getKey();
        $voucher->save();

        foreach (array_values(array_filter($lines, fn (array $line): bool => JournalVoucher::fils($line['amount']) !== 0)) as $position => $line) {
            $voucher->lines()->create([
                'ledger_account_id' => $line['account'],
                'party_id' => $line['party'] ?? null,
                'matter_id' => $line['matter'] ?? null,
                'description' => mb_substr((string) ($line['description'] ?? ''), 0, 255) ?: null,
                'debit' => max(0, round($line['amount'], 2)),
                'credit' => max(0, -round($line['amount'], 2)),
                'currency' => $line['currency'] ?? null,
                'currency_amount' => $line['currency_amount'] ?? null,
                'position' => $position,
            ]);
        }

        $this->assertPostable($voucher, $company);
        $voucher->approved_by = $approvedBy;
        $voucher->approved_at = $approvedBy === null ? null : now();
        $this->enter($voucher, $by);
        $voucher->save();

        return $voucher;
    }

    public function submit(JournalVoucher $voucher): JournalVoucher
    {
        return $this->move($voucher, JournalVoucherStatus::DRAFT, function (JournalVoucher $voucher, Company $company): void {
            $this->assertPostable($voucher, $company);
            $voucher->status = JournalVoucherStatus::AWAITING_APPROVAL;
        });
    }

    public function approve(JournalVoucher $voucher, User $by): JournalVoucher
    {
        return $this->move($voucher, JournalVoucherStatus::AWAITING_APPROVAL, function (JournalVoucher $voucher) use ($by): void {
            if ((int) $voucher->created_by === (int) $by->getKey() && ! $by->hasRole(Utils::getSuperAdminName())) {
                throw new RuntimeException(__('A voucher is approved by someone other than who prepared it.'));
            }

            $voucher->status = JournalVoucherStatus::APPROVED;
            $voucher->approved_by = $by->getKey();
            $voucher->approved_at = now();
        });
    }

    /** Back to its preparer to be corrected: an approval does not outlive a change. */
    public function returnToDraft(JournalVoucher $voucher): JournalVoucher
    {
        return $this->move($voucher, [JournalVoucherStatus::AWAITING_APPROVAL, JournalVoucherStatus::APPROVED], function (JournalVoucher $voucher): void {
            $voucher->status = JournalVoucherStatus::DRAFT;
            $voucher->approved_by = null;
            $voucher->approved_at = null;
        });
    }

    public function post(JournalVoucher $voucher, User $by): JournalVoucher
    {
        return $this->move($voucher, JournalVoucherStatus::APPROVED, function (JournalVoucher $voucher, Company $company) use ($by): void {
            // Again: a month may have closed, or an account been made inactive, since it was sent for approval.
            $this->assertPostable($voucher, $company);
            $this->enter($voucher, $by);
        });
    }

    /**
     * Takes a posted voucher back by one of its own, its debits and credits changed over — posted at once: it is the
     * reversing that is allowed or not. Opening balances are taken back on their own date; the voucher of an invoice,
     * a payment … only through it ($bySource), its VAT taken back with it.
     */
    public function reverse(JournalVoucher $voucher, User $by, CarbonInterface $date, string $reason, bool $bySource = false): JournalVoucher
    {
        return DB::transaction(function () use ($voucher, $by, $date, $reason, $bySource): JournalVoucher {
            $company = $this->books->lock((int) $voucher->company_id);
            $voucher = JournalVoucher::query()->with('lines')->findOrFail($voucher->getKey());

            if (! $voucher->isPosted() || $voucher->kind === JournalVoucherKind::REVERSAL) {
                throw new RuntimeException(__('Only a posted voucher that is not itself a reversal can be reversed.'));
            }
            if ($voucher->source_type !== null && ! $bySource) {
                throw new RuntimeException(__('This voucher is taken back from the document that wrote it.'));
            }
            if ($voucher->reversal()->exists()) {
                throw new RuntimeException(__('This voucher was already reversed.'));
            }

            $opening = $voucher->kind === JournalVoucherKind::OPENING;
            $date = $opening ? $voucher->date : $date;

            if ($date->toDateString() < $voucher->date->toDateString()) {
                throw new RuntimeException(__('A reversal is not dated before the voucher it reverses.'));
            }
            $this->assertNotReconciled($voucher, $date);
            $opening ? $this->assertNothingClosed($company) : $this->books->assertOpen($company, $date);

            $reversal = new JournalVoucher([
                'company_id' => $company->getKey(),
                'kind' => JournalVoucherKind::REVERSAL,
                'date' => $date->toDateString(),
                'reference' => $voucher->number(),
                'description' => __('Reversal of :number: :reason', ['number' => $voucher->number(), 'reason' => $reason]),
            ]);
            $reversal->reverses_id = $voucher->getKey();
            $reversal->source()->associate($voucher->source);
            $reversal->created_by = $by->getKey();
            $reversal->save();

            foreach ($voucher->lines as $line) {
                $reversal->lines()->create([
                    ...$line->only(['ledger_account_id', 'matter_id', 'party_id', 'description', 'currency', 'currency_amount', 'position']),
                    'debit' => $line->credit,
                    'credit' => $line->debit,
                ]);
            }

            $reversal->approved_by = $by->getKey();
            $reversal->approved_at = now();
            $this->enter($reversal, $by);
            $reversal->save();

            foreach ($voucher->vatEntries as $entry) {
                $reversal->vatEntries()->create([
                    ...$entry->only(['company_id', 'side', 'code', 'emirate', 'party_id']),
                    'date' => $date->toDateString(),
                    'net' => -(float) $entry->net,
                    'vat' => -(float) $entry->vat,
                    'description' => $reversal->description,
                ]);
            }

            return $reversal;
        });
    }

    /**
     * What keeps it out of the books, in words; empty when nothing does.
     *
     * @return list<string>
     */
    public function problems(JournalVoucher $voucher): array
    {
        $lines = $voucher->lines()->with('account')->get();
        $problems = [];

        if ($lines->count() < 2) {
            $problems[] = __('A voucher has at least two lines.');
        }

        foreach ($lines->values() as $index => $line) {
            /** @var JournalLine $line */
            $debit = JournalVoucher::fils($line->debit);
            $credit = JournalVoucher::fils($line->credit);
            $which = ['line' => $index + 1];

            if ($debit < 0 || $credit < 0 || ($debit > 0) === ($credit > 0)) {
                $problems[] = __('Line :line needs either a debit or a credit, above zero.', $which);
            }
            if ($line->account->is_group || ! $line->account->is_active) {
                $problems[] = __('Line :line: nothing can be posted to :account.', [...$which, 'account' => $line->account->label()]);
            }
            if ($line->account->currency !== null && ($line->currency !== $line->account->currency || $line->currency_amount === null)) {
                $problems[] = __('Line :line: enter the amount in :currency too, as :account is kept in it.', [...$which, 'currency' => $line->account->currency, 'account' => $line->account->label()]);
            }
            if ($line->account->needs_party && $line->party_id === null) {
                $problems[] = __('Line :line: :account needs the party it is about.', [...$which, 'account' => $line->account->label()]);
            }
        }

        if ($lines->sum(fn (JournalLine $line): int => JournalVoucher::fils($line->debit) - JournalVoucher::fils($line->credit)) !== 0) {
            $problems[] = __('Debits and credits are not equal.');
        }

        return $problems;
    }

    /** What the bank showed stays with the statement it was on: taken back only after it. */
    private function assertNotReconciled(JournalVoucher $voucher, CarbonInterface $date): void
    {
        $statement = BankStatement::query()
            ->whereHas('matches.entries', fn (Builder $query) => $query->where('journal_voucher_id', $voucher->getKey()))
            ->orderByDesc('ends_on')
            ->first();

        if ($statement !== null && ! $statement->isClosed()) {
            throw new RuntimeException(__('This is matched on the bank statement until :date. Take the match back first.', ['date' => Dates::date($statement->ends_on)]));
        }
        if ($statement !== null && $date->toDateString() <= $statement->ends_on->toDateString()) {
            throw new RuntimeException(__('This is on the reconciled bank statement until :date. Reverse it on a later date.', ['date' => Dates::date($statement->ends_on)]));
        }
    }

    private function assertPostable(JournalVoucher $voucher, Company $company): void
    {
        if ($problems = $this->problems($voucher)) {
            throw new RuntimeException(implode(' ', $problems));
        }

        if ($voucher->kind !== JournalVoucherKind::OPENING) {
            $this->books->assertOpen($company, $voucher->date);

            return;
        }

        if ($voucher->date->toDateString() !== $this->books->openingDate($company)->toDateString()) {
            throw new RuntimeException(__('Opening balances are dated the day before the books start.'));
        }
        if ($this->books->hasOpening($company)) {
            throw new RuntimeException(__('The opening balances of this company are already posted. Reverse them first.'));
        }
        $this->assertNothingClosed($company);
    }

    /** Opening balances run through every month: none may be closed over them. */
    private function assertNothingClosed(Company $company): void
    {
        if ($this->books->lastClosed($company) !== null) {
            throw new RuntimeException(__('Opening balances cannot change once a month is closed. Reopen the closed months first.'));
        }
    }

    /** Numbers it, next in its company's year (the company is locked), and marks it posted. */
    private function enter(JournalVoucher $voucher, User $by): void
    {
        $year = (int) $voucher->date->year;

        $voucher->year = $year;
        $voucher->sequence = 1 + (int) JournalVoucher::query()->where('company_id', $voucher->company_id)->where('year', $year)->max('sequence');
        $voucher->status = JournalVoucherStatus::POSTED;
        $voucher->posted_by = $by->getKey();
        $voucher->posted_at = now();
    }

    /**
     * @param  JournalVoucherStatus|list<JournalVoucherStatus>  $from
     * @param  callable(JournalVoucher, Company): void  $step
     */
    private function move(JournalVoucher $voucher, JournalVoucherStatus|array $from, callable $step): JournalVoucher
    {
        DB::transaction(function () use ($voucher, $from, $step): void {
            $company = $this->books->lock((int) $voucher->company_id);
            // As it is now, not as the page had it: someone else may have moved it.
            $fresh = JournalVoucher::query()->findOrFail($voucher->getKey());

            if (! in_array($fresh->status, is_array($from) ? $from : [$from], true)) {
                throw new RuntimeException(__('This voucher is :status now. Refresh the page.', ['status' => $fresh->status->getLabel()]));
            }

            $step($fresh, $company);
            $fresh->save();
        });

        return $voucher->refresh();
    }
}
