<?php

namespace App\Services\Accounting;

use App\Enums\BookEntryStatus;
use App\Enums\MoneyEntryKind;
use App\Models\Company;
use App\Models\JournalLine;
use App\Models\JournalVoucher;
use App\Models\LedgerAccount;
use App\Models\MoneyEntry;
use App\Models\MoneyLine;
use App\Models\TradeDocument;
use App\Models\User;
use BezhanSalleh\FilamentShield\Support\Utils;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Money received and paid, on its way into the books. A receipt is posted by the accountant; a payment first needs a
 * manager's approval — not its preparer's. Either is taken back by cancelling it: a voucher reverses its own.
 */
class MoneyEntries
{
    public function __construct(private readonly Books $books, private readonly JournalVouchers $vouchers) {}

    /** The lines of every receipt and payment not cancelled, a draft's too. @return Builder<MoneyLine> */
    public static function recordedLines(): Builder
    {
        return MoneyLine::query()->whereHas('entry', fn (Builder $query) => $query->where('status', '!=', BookEntryStatus::CANCELLED->value));
    }

    /** The money that moves: its lines together. */
    public function total(MoneyEntry $entry): MoneyEntry
    {
        $entry->amount = round((float) $entry->lines()->get()->sum(fn (MoneyLine $line): float => $line->total()), 2);
        $entry->save();

        return $entry;
    }

    public function submit(MoneyEntry $entry): MoneyEntry
    {
        return $this->move($entry, BookEntryStatus::DRAFT, function (MoneyEntry $entry, Company $company): void {
            $this->assertPayment($entry);
            $this->total($entry);
            $this->assertReady($entry, $company);
            $entry->status = BookEntryStatus::AWAITING_APPROVAL;
        });
    }

    public function approve(MoneyEntry $entry, User $by): MoneyEntry
    {
        return $this->move($entry, BookEntryStatus::AWAITING_APPROVAL, function (MoneyEntry $entry) use ($by): void {
            if ((int) $entry->created_by === (int) $by->getKey() && ! $by->hasRole(Utils::getSuperAdminName())) {
                throw new RuntimeException(__('A payment is approved by someone other than who prepared it.'));
            }

            $entry->status = BookEntryStatus::APPROVED;
            $entry->approved_by = $by->getKey();
            $entry->approved_at = now();
        });
    }

    /** Back to its preparer to be corrected: an approval does not outlive a change. */
    public function returnToDraft(MoneyEntry $entry): MoneyEntry
    {
        return $this->move($entry, [BookEntryStatus::AWAITING_APPROVAL, BookEntryStatus::APPROVED], function (MoneyEntry $entry): void {
            $entry->status = BookEntryStatus::DRAFT;
            $entry->approved_by = null;
            $entry->approved_at = null;
        });
    }

    /** A receipt from its draft; a payment once approved. */
    public function post(MoneyEntry $entry, User $by): MoneyEntry
    {
        $from = $entry->kind === MoneyEntryKind::PAYMENT ? BookEntryStatus::APPROVED : BookEntryStatus::DRAFT;

        return $this->move($entry, $from, function (MoneyEntry $entry, Company $company) use ($by): void {
            if ($entry->isDraft()) {
                $this->total($entry);
            }
            // Again: a month may have closed, or an invoice been settled otherwise, since it was prepared.
            $this->assertReady($entry, $company);
            $this->enter($entry, $company, $by);
        });
    }

    public function cancel(MoneyEntry $entry, User $by, CarbonInterface $date, string $reason): MoneyEntry
    {
        return $this->move($entry, BookEntryStatus::POSTED, function (MoneyEntry $entry) use ($by, $date, $reason): void {
            $this->vouchers->reverse($entry->voucher, $by, $date, $reason, bySource: true);
            $entry->status = BookEntryStatus::CANCELLED;
        });
    }

    /** What a customer paid ahead and is not used yet, in the company's books. */
    public function advanceOf(int $companyId, int $partyId): float
    {
        return $this->creditOn('customer_advances', $companyId, fn (Builder $query) => $query->where('party_id', $partyId));
    }

    /** What was received on a matter beyond its fees, and not given out yet. */
    public function advanceOnMatter(int $companyId, int $matterId): float
    {
        return $this->creditOn('customer_advances', $companyId, fn (Builder $query) => $query->where('matter_id', $matterId)->whereNull('party_id'));
    }

    /** An invoice settled from what its customer paid ahead: no money moves. */
    public function useAdvance(TradeDocument $invoice, float $amount, CarbonInterface $date, User $by): MoneyEntry
    {
        if (JournalVoucher::fils($amount) > JournalVoucher::fils($this->advanceOf((int) $invoice->company_id, (int) $invoice->party_id))) {
            throw new RuntimeException(__('The customer has not paid that much ahead.'));
        }

        return $this->settle($invoice, LedgerAccount::system('customer_advances'), $amount, $date, __('From what was paid ahead'), $by);
    }

    /** What a customer will not pay: an expense, the invoice settled by it. */
    public function writeOff(TradeDocument $invoice, float $amount, CarbonInterface $date, string $reason, User $by): MoneyEntry
    {
        return $this->settle($invoice, LedgerAccount::system('bad_debts'), $amount, $date, __('Written off: :reason', ['reason' => $reason]), $by);
    }

    private function settle(TradeDocument $invoice, LedgerAccount $against, float $amount, CarbonInterface $date, string $why, User $by): MoneyEntry
    {
        if ($amount <= 0) {
            throw new RuntimeException(__('Its total must be above zero.'));
        }

        return DB::transaction(function () use ($invoice, $against, $amount, $date, $why, $by): MoneyEntry {
            $entry = MoneyEntry::create([
                ...$invoice->only(['company_id', 'party_id', 'matter_id']),
                'kind' => MoneyEntryKind::RECEIPT,
                'date' => $date->toDateString(),
                'description' => $why,
            ]);
            $entry->lines()->create(['trade_document_id' => $invoice->getKey(), 'matter_id' => $invoice->matter_id, 'net' => $amount]);
            $entry->lines()->create(['ledger_account_id' => $against->getKey(), 'party_id' => $invoice->party_id, 'matter_id' => $invoice->matter_id, 'description' => $why, 'net' => -$amount]);

            return $this->post($entry, $by);
        });
    }

    private function creditOn(string $account, int $companyId, callable $of): float
    {
        return round((float) JournalLine::query()
            ->where('ledger_account_id', LedgerAccount::system($account)->getKey())
            ->whereHas('voucher', fn (Builder $query) => $query->posted()->where('company_id', $companyId))
            ->tap($of)
            ->sum(DB::raw('credit - debit')), 2);
    }

    private function assertPayment(MoneyEntry $entry): void
    {
        if ($entry->kind !== MoneyEntryKind::PAYMENT) {
            throw new RuntimeException(__('A receipt needs no approval: post it.'));
        }
    }

    private function assertReady(MoneyEntry $entry, Company $company): void
    {
        $this->books->assertOpen($company, $entry->date);

        $receipt = $entry->kind === MoneyEntryKind::RECEIPT;
        $lines = $entry->lines()->with(['account', 'document'])->get();
        $problems = [];
        $moves = JournalVoucher::fils($entry->amount);

        if ($lines->isEmpty() || $moves < 0 || ($moves === 0 && $lines->count() < 2)) {
            $problems[] = __('Its total must be above zero.');
        }
        if ($moves !== 0 && ! ($entry->account?->holds_money && $entry->account->is_active && ! $entry->account->is_group)) {
            $problems[] = __('Choose the bank or cash account.');
        }

        foreach ($lines->values() as $index => $line) {
            /** @var MoneyLine $line */
            $document = $line->document;

            if ($document === null) {
                $problems[] = LinePosting::problem($line, $index + 1, ($line->party_id ?? $entry->party_id) !== null, $receipt ? 0.05 : 1.0);

                continue;
            }
            if (! $document->isPosted() || $document->kind !== $entry->kind->settles() || (int) $document->company_id !== (int) $entry->company_id) {
                $problems[] = __(':number cannot be settled here.', ['number' => $document->displayNumber()]);
            } elseif ((float) $line->net <= 0) {
                $problems[] = __('Line :line: enter how much of it is settled.', ['line' => $index + 1]);
            }
        }

        foreach ($lines->whereNotNull('trade_document_id')->groupBy('trade_document_id') as $settling) {
            $document = $settling->first()->document;

            if (JournalVoucher::fils($settling->sum('net')) > JournalVoucher::fils($document->openAmount())) {
                $problems[] = __('It is more than what is owed on :number: :open.', ['number' => $document->displayNumber(), 'open' => number_format($document->openAmount(), 2)]);
            }
        }

        if ($problems = array_filter($problems)) {
            throw new RuntimeException(implode(' ', $problems));
        }
    }

    private function enter(MoneyEntry $entry, Company $company, User $by): void
    {
        $receipt = $entry->kind === MoneyEntryKind::RECEIPT;
        $side = $receipt ? -1 : 1;
        $control = (int) LedgerAccount::system($entry->kind->settles()->controlKey())->getKey();
        $ledger = $vat = [];

        foreach ($entry->lines()->with('document')->get() as $line) {
            if ($line->document !== null) {
                $ledger[] = ['account' => $control, 'amount' => (float) $line->net * $side, 'party' => $line->document->party_id, 'matter' => $line->matter_id ?? $line->document->matter_id, 'description' => $line->description ?: $line->document->displayNumber()];

                continue;
            }

            $posting = LinePosting::of($line, $receipt, 1, $line->party_id ?? $entry->party_id);
            $ledger = [...$ledger, ...$posting['ledger']];
            $vat = [...$vat, ...$posting['vat']];
        }

        $entry->year = (int) $entry->date->year;
        $entry->sequence = 1 + (int) MoneyEntry::query()
            ->where('company_id', $company->getKey())->where('kind', $entry->kind->value)->where('year', $entry->year)
            ->max('sequence');

        $voucher = $this->vouchers->record(
            $entry,
            $entry->kind->voucherKind(),
            $company,
            $entry->date,
            implode(' — ', array_filter([$entry->displayNumber(), $entry->party?->name, $entry->description])),
            $entry->reference,
            [
                ...((float) $entry->amount !== 0.0 ? [[
                    'account' => (int) $entry->ledger_account_id,
                    'amount' => -(float) $entry->amount * $side,
                    'party' => $entry->party_id,
                    'matter' => $entry->matter_id,
                    'description' => $entry->description,
                ]] : []),
                ...$ledger,
            ],
            $by,
            $entry->approved_by,
        );

        foreach ($vat as $row) {
            $voucher->vatEntries()->create([...$row, 'company_id' => $company->getKey(), 'date' => $entry->date->toDateString()]);
        }

        $entry->journal_voucher_id = $voucher->getKey();
        $entry->status = BookEntryStatus::POSTED;
        $entry->posted_by = $by->getKey();
        $entry->posted_at = now();
    }

    /**
     * @param  BookEntryStatus|list<BookEntryStatus>  $from
     * @param  callable(MoneyEntry, Company): void  $step
     */
    private function move(MoneyEntry $entry, BookEntryStatus|array $from, callable $step): MoneyEntry
    {
        DB::transaction(function () use ($entry, $from, $step): void {
            $company = $this->books->lock((int) $entry->company_id);
            // As it is now, not as the page had it: someone else may have moved it.
            $fresh = MoneyEntry::query()->findOrFail($entry->getKey());

            if (! in_array($fresh->status, is_array($from) ? $from : [$from], true)) {
                throw new RuntimeException(__('This document is :status now. Refresh the page.', ['status' => $fresh->status->getLabel()]));
            }

            $step($fresh, $company);
            $fresh->save();
        });

        return $entry->refresh();
    }
}
