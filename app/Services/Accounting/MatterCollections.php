<?php

namespace App\Services\Accounting;

use App\Enums\BookEntryStatus;
use App\Enums\FeeType;
use App\Enums\MoneyEntryKind;
use App\Enums\MoneyMethod;
use App\Enums\TradeDocumentKind;
use App\Enums\VatCode;
use App\Models\Allocation;
use App\Models\Company;
use App\Models\Fee;
use App\Models\JournalVoucher;
use App\Models\LedgerAccount;
use App\Models\Matter;
use App\Models\MoneyEntry;
use App\Models\MoneyLine;
use App\Models\Party;
use App\Models\TradeDocument;
use App\Models\TradeDocumentLine;
use App\Models\User;
use App\Support\MatterSearch;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * What the matters collected, into the books. A collection on an invoiced fee settles its invoice; on a fee with none —
 * the courts' deposits — it is the fee's income and VAT on the day. A draft invoice of the fee is issued by it. What a client paid beyond the fee is held until the
 * matter's office share gives it to the partner's current account; an office share with nothing held is taken off the
 * fee's income. A court's penalty, a discount or what was not collected is taken off the money. The matter's expenses
 * are held for the client.
 */
class MatterCollections
{
    public function __construct(private readonly Books $books, private readonly TradeDocuments $documents, private readonly MoneyEntries $money) {}

    /** The collections since the books started that are on no receipt. @return Builder<Allocation> */
    public function pending(Company $company): Builder
    {
        return Allocation::query()
            ->whereHas('fee')
            ->where('allocations.date', '>=', $company->booksOpenFrom()?->toDateString() ?? '9999-12-31')
            ->whereNotIn('allocations.id', MoneyEntries::recordedLines()->whereNotNull('money_lines.allocation_id')->select('money_lines.allocation_id'));
    }

    /**
     * Collections of one matter, as one receipt, posted — on the day given, or on the last of theirs. More taken off
     * than collected: a payment instead, a draft for approval.
     *
     * @param  Collection<int, Allocation>  $allocations
     * @param  TradeDocument|null  $settles  the invoice they are of when the fee is on none here: one owed before the books started
     */
    public function record(Company $company, Collection $allocations, LedgerAccount $account, MoneyMethod $method, ?string $reference, ?CarbonInterface $date, User $by, ?TradeDocument $settles = null): MoneyEntry
    {
        return DB::transaction(function () use ($company, $allocations, $account, $method, $reference, $date, $by, $settles): MoneyEntry {
            $company = $this->books->lock((int) $company->getKey());

            if ($allocations->isEmpty() || $allocations->pluck('matter_id')->unique()->count() !== 1) {
                throw new RuntimeException(__('A receipt is of one matter\'s collections.'));
            }
            if ($this->pending($company)->whereKey($allocations->pluck('id')->all())->count() !== $allocations->count()) {
                throw new RuntimeException(__('A collection chosen is already recorded in the books, or dated before they start.'));
            }

            if ($account->currency !== null) {
                throw new RuntimeException(__('The collections of a matter are in dirhams: choose a dirham account.'));
            }

            if ($settles === null) {
                $this->issueDrafts($allocations, $date ?? $allocations->max('date'), $by);
            }

            $lines = $this->lines($company, $allocations, $settles);
            $total = array_sum(array_map(fn (array $line): int => JournalVoucher::fils($line['net']) + JournalVoucher::fils($line['vat'] ?? 0), $lines));
            $kind = $total < 0 ? MoneyEntryKind::PAYMENT : MoneyEntryKind::RECEIPT;
            $matter = $allocations->first()->matter()->withTrashed()->first();

            $entry = MoneyEntry::create([
                'company_id' => $company->getKey(),
                'kind' => $kind,
                'matter_id' => $matter?->getKey(),
                'ledger_account_id' => $total === 0 ? null : $account->getKey(),
                'method' => $method,
                'date' => ($date ?? $allocations->max('date'))->toDateString(),
                'reference' => $reference,
                'description' => $matter ? __('Matter').' '.MatterSearch::label($matter, short: true) : null,
            ]);

            foreach (array_values($lines) as $position => $line) {
                if ($kind === MoneyEntryKind::PAYMENT) {
                    if (isset($line['trade_document_id']) || ($line['vat'] ?? 0) != 0) {
                        throw new RuntimeException(__('More is taken off than was collected: record the fee\'s collection and what is taken off it separately.'));
                    }
                    $line['net'] = -$line['net'];
                }
                $entry->lines()->create([...$line, 'matter_id' => $matter?->getKey(), 'position' => $position]);
            }

            return $kind === MoneyEntryKind::PAYMENT ? $this->money->total($entry) : $this->money->post($entry, $by);
        });
    }

    /**
     * What of a matter's fees is still to be collected, the oldest first.
     *
     * @return Collection<int, Fee>
     */
    public function uncollected(int $matterId): Collection
    {
        return Fee::query()->where('matter_id', $matterId)->withSum('allocations as collected', 'amount')->orderBy('date')->orderBy('id')->get()
            ->filter(fn (Fee $fee): bool => ! $fee->type->isNegative() && self::left($fee) > 0)
            ->values();
    }

    /** What is left to collect on a fee of uncollected(). */
    public static function left(Fee $fee): float
    {
        return round($fee->total - (float) $fee->getAttribute('collected'), 2);
    }

    /**
     * Money received on a matter, all in one step: collected on the fees chosen, the oldest first — with collections
     * already on the matter, if some of it is those — their invoice made when there is a customer and they have none,
     * issued, and settled by the receipt.
     *
     * @param  list<int>  $feeIds
     * @param  list<int>  $allocationIds  collections of the matter not in the books yet
     */
    public function collect(Company $company, Matter $matter, array $feeIds, array $allocationIds, float $amount, LedgerAccount $account, MoneyMethod $method, ?string $reference, CarbonInterface $date, User $by, ?Party $customer = null, ?TradeDocument $settles = null): MoneyEntry
    {
        return DB::transaction(function () use ($company, $matter, $feeIds, $allocationIds, $amount, $account, $method, $reference, $date, $by, $customer, $settles): MoneyEntry {
            $company = $this->books->lock((int) $company->getKey());
            $this->books->assertOpen($company, $date);

            $chosen = $this->pending($company)->where('allocations.matter_id', $matter->getKey())->whereKey($allocationIds)->with('fee')->get();
            $fees = $this->uncollected((int) $matter->getKey())->whereIn('id', $feeIds)->values();

            if ($chosen->count() !== count(array_unique($allocationIds)) || $fees->count() !== count(array_unique($feeIds))) {
                throw new RuntimeException(__('One of them is already collected or recorded. Refresh the page.'));
            }
            if ($chosen->isEmpty() && $fees->isEmpty()) {
                throw new RuntimeException(__('Tick the fees it was received for.'));
            }

            $parts = $this->share($matter, $fees, round($amount - (float) $chosen->sum('amount'), 2), $amount, (float) $chosen->sum('amount'));

            if ($settles === null) {
                $this->invoice($company, $fees->concat($chosen->pluck('fee'))->unique('id'), $customer, $date);
            }

            foreach ($fees as $fee) {
                $chosen->push(Allocation::create(['fee_id' => $fee->getKey(), 'matter_id' => $matter->getKey(), 'amount' => $parts[$fee->getKey()], 'date' => $date->toDateString(), 'description' => $reference]));
            }

            return $this->record($company, $chosen, $account, $method, $reference, $date, $by, $settles);
        });
    }

    /** A draft invoice, to the customer, of the fees that can have one and have none yet. @param Collection<int, Fee> $fees */
    public function invoice(Company $company, Collection $fees, ?Party $customer, CarbonInterface $date): void
    {
        $without = $customer === null ? $fees->take(0) : $this->documents->feesToInvoice($company)->whereKey($fees->pluck('id')->all())->orderBy('fees.date')->orderBy('fees.id')->get();

        if ($without->isNotEmpty()) {
            $this->documents->draftFromFees($company, $without, $customer, $date);
        }
    }

    /**
     * How the money falls on the fees: each its own balance in turn, the last what remains. What a client pays for the
     * matter's office share too is on the fee, as it is when collected there.
     *
     * @param  Collection<int, Fee>  $fees
     * @return array<int, float> fee id => amount
     */
    private function share(Matter $matter, Collection $fees, float $money, float $received, float $before): array
    {
        $parts = [];
        $left = $money;

        foreach ($fees as $fee) {
            $parts[$fee->getKey()] = round(min(max(0.0, $left), self::left($fee)), 2);
            $left = round($left - $parts[$fee->getKey()], 2);

            if ($parts[$fee->getKey()] <= 0) {
                throw new RuntimeException(__('The :amount received does not reach every fee ticked. Tick fewer.', ['amount' => number_format($received, 2)]));
            }
        }

        $first = $fees->first(fn (Fee $fee): bool => $fee->type->carriesVat());

        if ($left > 0 && $first !== null && $left <= $this->shareOwed($matter)) {
            $parts[$first->getKey()] = round($parts[$first->getKey()] + $left, 2);
            $left = 0.0;
        }
        if ($left !== 0.0) {
            throw new RuntimeException(__(':amount was received, and what is ticked comes to :ticked: they are to be equal, or the fees more.', ['amount' => number_format($received, 2), 'ticked' => number_format($before + $money - $left, 2)]));
        }

        return $parts;
    }

    /** What the matter's office shares still leave room for above its fees: what a client pays over them. */
    private function shareOwed(Matter $matter): float
    {
        $fees = Fee::query()->where('matter_id', $matter->getKey())->withSum('allocations as collected', 'amount')->get();

        return round($fees->filter(fn (Fee $fee): bool => $fee->type === FeeType::OFFICE_SHARE)->sum(fn (Fee $fee): float => abs($fee->total))
            - $fees->reject(fn (Fee $fee): bool => $fee->type->isNegative())->sum(fn (Fee $fee): float => max(0.0, -self::left($fee))), 2);
    }

    /**
     * The fees' invoices still drafts, issued on the day of the money: the supply is taxed then at the latest, and what
     * is not issued has no earlier date to keep.
     *
     * @param  Collection<int, Allocation>  $allocations
     */
    private function issueDrafts(Collection $allocations, CarbonInterface $date, User $by): void
    {
        foreach ($allocations->loadMissing('fee')->filter(fn (Allocation $allocation): bool => $allocation->fee->type->carriesVat() && (float) $allocation->amount > 0)->pluck('fee')->unique('id') as $fee) {
            // Asked again each time: one invoice may have several of the fees.
            $draft = $this->documents->draftOf($fee);

            if ($draft === null) {
                continue;
            }
            if (! $by->can('Post:TradeDocument')) {
                throw new RuntimeException(__('The fee\'s invoice is still a draft: it is issued first, by whoever may issue invoices.'));
            }

            $draft->update(['date' => $date->toDateString(), 'due_date' => $draft->due_date?->lt($date) ? null : $draft->due_date]);
            $this->documents->post($draft, $by);
        }
    }

    /**
     * What each collection is in the books, a line or more: above zero, received or credited; below, taken off.
     *
     * @param  Collection<int, Allocation>  $allocations  of one matter
     * @return list<array<string, mixed>> for MoneyLine
     */
    public function lines(Company $company, Collection $allocations, ?TradeDocument $settles = null): array
    {
        $lines = [];
        $matterId = (int) $allocations->first()->matter_id;
        // Received on the matter beyond its fees and still held; and per fee and invoice, what these lines already take.
        $held = $this->money->advanceOnMatter((int) $company->getKey(), $matterId);
        $taken = $invoiced = [];
        $system = fn (string $key): int => (int) LedgerAccount::system($key)->getKey();

        foreach ($allocations->loadMissing('fee')->sortBy([['amount', 'desc'], ['id', 'asc']]) as $allocation) {
            $fee = $allocation->fee;
            $amount = round((float) $allocation->amount, 2);
            $about = ['fee_id' => $fee->getKey(), 'allocation_id' => $allocation->getKey(), 'allocation_amount' => $amount, 'description' => trim($fee->type->getLabel().($allocation->description ? ' — '.$allocation->description : ''))];
            $about['description'] = mb_substr($about['description'], 0, 255);
            $off = abs($amount);

            if ($fee->type->carriesVat() && $amount > 0) {
                [$before, $vatBefore] = $taken[$fee->getKey()] ??= $this->takenOf($fee);
                $take = round(min($amount, max(0.0, $fee->total - $before)), 2);
                $invoice = $this->documents->invoiceOf($fee) ?? $settles;

                if ($invoice?->isForeign()) {
                    throw new RuntimeException(__(':number is in :currency: record what was received on it from its own page.', ['number' => $invoice->displayNumber(), 'currency' => $invoice->currency]));
                }
                if ($invoice !== null) {
                    $open = $invoiced[$invoice->getKey()] ??= $invoice->openAmount();
                    $take = round(min($amount, max(0.0, $open)), 2);
                    $invoiced[$invoice->getKey()] = round($open - $take, 2);
                    if ($take > 0) {
                        $lines[] = [...$about, 'trade_document_id' => $invoice->getKey(), 'net' => $take];
                    }
                } elseif ($take > 0) {
                    // Paid in full by this one: whatever is left of its VAT, so a fee's parts add up to it.
                    $vat = JournalVoucher::fils($before + $take) === JournalVoucher::fils($fee->total)
                        ? round((float) $fee->vat - $vatBefore, 2)
                        : round($take * (float) $fee->vat / $fee->total, 2);
                    $lines[] = [...$about, 'ledger_account_id' => TradeDocuments::incomeAccountOf($fee)->getKey(), 'net' => round($take - $vat, 2), 'vat' => $vat, 'vat_code' => TradeDocuments::vatCodeOf($fee)];
                    $taken[$fee->getKey()] = [$before + $take, $vatBefore + $vat];
                }

                if (JournalVoucher::fils($amount - $take) > 0) {
                    $lines[] = [...$about, 'ledger_account_id' => $system('customer_advances'), 'net' => round($amount - $take, 2)];
                    $held = round($held + $amount - $take, 2);
                }

                continue;
            }

            if ($fee->type === FeeType::OFFICE_SHARE) {
                $partner = $company->partner_id
                    ?? throw new RuntimeException(__('Choose whose current account the office shares go to first (Human Resources → Companies).'));
                $fromHeld = round(min($off, max(0.0, $held)), 2);
                $held = round($held - $fromHeld, 2);

                if ($fromHeld > 0) {
                    $lines[] = [...$about, 'ledger_account_id' => $system('customer_advances'), 'net' => -$fromHeld];
                }
                if (JournalVoucher::fils($off - $fromHeld) > 0) {
                    $lines[] = [...$about, 'ledger_account_id' => $system('fee_income'), 'net' => -round($off - $fromHeld, 2)];
                }
                $lines[] = [...$about, 'ledger_account_id' => $system(LedgerAccount::PARTNER_CURRENT), 'party_id' => $partner, 'net' => $off];

                continue;
            }

            $lines = [...$lines, ...match ($fee->type) {
                // An expense, owed to the marketer until it is paid.
                FeeType::MARKETING => [
                    [...$about, 'ledger_account_id' => $system('marketing_commissions'), 'net' => -$off],
                    [...$about, 'ledger_account_id' => $system('commissions_payable'), 'net' => $off],
                ],
                FeeType::COURT_PENALITY => [[...$about, 'ledger_account_id' => $system('court_penalties'), 'net' => $amount]],
                FeeType::DISCOUNT => [[...$about, 'ledger_account_id' => $system('discounts'), 'net' => $amount]],
                FeeType::UNCOLLECTED => [[...$about, 'ledger_account_id' => $system('bad_debts'), 'net' => $amount]],
                // A VAT row of before: all VAT.
                FeeType::VAT => [[...$about, 'ledger_account_id' => $system('fee_income'), 'net' => 0, 'vat' => $amount, 'vat_code' => VatCode::STANDARD]],
                // The client's money, for the matter's expenses; a fee's collection taken back is as its own.
                default => [[...$about, 'ledger_account_id' => $fee->type->isPassThrough() ? $system('matter_expenses_held') : TradeDocuments::incomeAccountOf($fee)->getKey(), 'net' => $amount]],
            }];
        }

        return $lines;
    }

    /**
     * Where the matters and the books no longer agree: a collection changed or deleted since it was recorded, a fee
     * since it was invoiced.
     *
     * @return Collection<string, array{what: string, matter_id: int|null, books: float, matter: float|null, entry_id?: int, document_id?: int, number: string}>
     */
    public function differences(Company $company): Collection
    {
        $live = fn (Builder $query) => $query->where('company_id', $company->getKey())->where('status', '!=', BookEntryStatus::CANCELLED->value);

        $collections = MoneyLine::query()->whereNotNull('allocation_id')->whereHas('entry', $live)->with('entry')->get()->unique('allocation_id');
        $now = Allocation::query()->whereKey($collections->pluck('allocation_id')->all())->pluck('amount', 'id');

        $changed = $collections
            ->filter(fn (MoneyLine $line): bool => ! $now->has($line->allocation_id) || JournalVoucher::fils($now[$line->allocation_id]) !== JournalVoucher::fils($line->allocation_amount))
            ->mapWithKeys(fn (MoneyLine $line): array => ['c'.$line->allocation_id => [
                'what' => $now->has($line->allocation_id) ? __('Collection changed') : __('Collection deleted'),
                'matter_id' => $line->matter_id,
                'books' => (float) $line->allocation_amount,
                'matter' => $now->has($line->allocation_id) ? (float) $now[$line->allocation_id] : null,
                'entry_id' => $line->money_entry_id,
                'number' => $line->entry->displayNumber(),
            ]]);

        // An invoiced fee as it was: with the credit notes on it since given back.
        $invoiced = TradeDocumentLine::query()->whereNotNull('fee_id')
            ->whereHas('document', fn (Builder $query) => $live($query)->where('kind', TradeDocumentKind::INVOICE->value))
            ->with('document')->get();
        $fees = Fee::query()->whereKey($invoiced->pluck('fee_id')->all())->with('creditNotes')->get()->keyBy('id');

        $feesChanged = $invoiced
            ->mapWithKeys(function (TradeDocumentLine $line) use ($fees): array {
                $fee = $fees->get($line->fee_id);

                return ['f'.$line->getKey() => [
                    'what' => $fee ? __('Fee changed') : __('Fee deleted'),
                    'matter_id' => $line->matter_id,
                    'books' => $line->total(),
                    'matter' => $fee ? round($fee->total + (float) $fee->creditNotes->sum(fn ($note): float => $note->total), 2) : null,
                    'document_id' => $line->trade_document_id,
                    'number' => $line->document->displayNumber(),
                ]];
            })
            ->filter(fn (array $row): bool => $row['matter'] === null || JournalVoucher::fils($row['matter']) !== JournalVoucher::fils($row['books']));

        return $changed->union($feesChanged);
    }

    /** What of a fee is income already, and of its VAT. @return array{float, float} */
    private function takenOf(Fee $fee): array
    {
        $lines = MoneyEntries::recordedLines()
            ->where('fee_id', $fee->getKey())
            ->whereNull('trade_document_id')
            ->where('ledger_account_id', '!=', LedgerAccount::system('customer_advances')->getKey())
            ->get();

        return [round((float) $lines->sum(fn (MoneyLine $line): float => $line->total()), 2), round((float) $lines->sum(fn (MoneyLine $line): float => (float) $line->vat), 2)];
    }
}
