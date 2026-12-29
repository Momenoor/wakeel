<?php

namespace App\Services\Accounting;

use App\Enums\BookEntryStatus;
use App\Enums\TradeDocumentKind;
use App\Models\Company;
use App\Models\Fee;
use App\Models\Matter;
use App\Models\Party;
use App\Models\TradeDocument;
use App\Models\TradeDocumentLine;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The tax invoice of a matter's fee, from the matter's side. A fee added makes a draft of it, which follows the fee
 * while it is a draft: changed with it, and gone with it. It is issued by the accountant, or by itself when the fee is
 * collected into the books (MatterCollections) — issued, it can only be credited.
 */
class FeeInvoices
{
    public function __construct(private readonly TradeDocuments $documents) {}

    /** Said by whose(): the matter's court. */
    public const COURT = 'court';

    /** Whether the accounting is used at all, and a company's books are open. */
    public static function inUse(): bool
    {
        return (bool) config('modules.mms_accounting', true) && Company::withBooks() !== [];
    }

    /** Whose books a matter's fees go to: the company of its last invoice, or the only one with books. */
    public function companyOf(Matter $matter): ?Company
    {
        $open = Company::withBooks();
        $last = $this->lastInvoice($matter)?->company_id;

        return match (true) {
            $last !== null && isset($open[$last]) => Company::query()->find($last),
            count($open) === 1 => Company::query()->find(array_key_first($open)),
            default => null,
        };
    }

    /**
     * Who a matter's fees are invoiced to unless told otherwise: whom the matter says, else as last time, else its court —
     * or, on a matter of one party, or of no court that is invoiced, that party: the first plaintiff, or the first there is.
     */
    public function customerOf(Matter $matter): ?Party
    {
        if ($told = $matter->invoiceParty ?? $this->lastInvoice($matter)?->party) {
            return $told;
        }

        $parties = $matter->mainPartiesOnly()->with('party')->orderBy('id')->get()->filter(fn ($row): bool => $row->party !== null);
        $whose = $this->whose($parties, (bool) $matter->court?->is_invoiced);

        return $whose === self::COURT ? $matter->court->customer() : $parties->firstWhere('party_id', $whose)?->party;
    }

    /**
     * The rule of customerOf() on parties and a court, saved or on the form: COURT, or a party's id; null for nobody.
     *
     * @param  Collection<array-key, mixed>  $parties  rows with party_id and type, in their order
     */
    public function whose(Collection $parties, bool $courtInvoiced): int|string|null
    {
        return $courtInvoiced && $parties->unique('party_id')->count() !== 1
            ? self::COURT
            : data_get($parties->firstWhere('type', 'plaintiff') ?? $parties->first(), 'party_id');
    }

    /** The one customer several matters have; null when they differ. @param Collection<int, Matter|null> $matters */
    public function customerOfAll(Collection $matters): ?int
    {
        $customers = $matters->filter()->unique('id')->map(fn (Matter $matter): ?int => $this->customerOf($matter)?->getKey())->unique();

        return $customers->count() === 1 ? $customers->first() : null;
    }

    /** The parties of matters and their courts, to choose the customer from. @param iterable<int> $matterIds @return array<int, string> */
    public function partiesOf(iterable $matterIds): array
    {
        $ids = collect($matterIds)->unique()->all();

        return Party::query()
            ->where(fn (Builder $query) => $query
                ->whereIn('id', DB::table('matter_party')->whereIn('matter_id', $ids)->select('party_id'))
                ->orWhereIn('id', DB::table('courts')->whereIn('id', DB::table('matters')->whereIn('id', $ids)->select('court_id'))->whereNotNull('party_id')->select('party_id')))
            ->orderBy('name')->pluck('name', 'id')->all();
    }

    /**
     * A draft invoice of fees just added to a matter; null when there is nothing to invoice, or nobody to invoice it
     * to, or no company to invoice it from — they then wait under "Fees to invoice".
     *
     * @param  Collection<int, Fee>  $fees  of one matter
     */
    public function draftFor(Matter $matter, Collection $fees, ?Party $customer = null, ?Company $company = null): ?TradeDocument
    {
        if (! self::inUse() || $fees->isEmpty()) {
            return null;
        }

        $company ??= $this->companyOf($matter);
        $customer ??= $this->customerOf($matter);

        if ($company === null || $customer === null) {
            return null;
        }

        $fees = $this->documents->feesToInvoice($company)->whereKey($fees->pluck('id')->all())->orderBy('fees.date')->orderBy('fees.id')->get();

        return $fees->isEmpty() ? null : $this->documents->draftFromFees($company, $fees, $customer, $fees->max('date'));
    }

    /** A fee changed: a line of a draft that still says what the fee said, says it as it is now. */
    public function follow(Fee $fee): void
    {
        $before = (new Fee)->setRawAttributes($fee->getRawOriginal());
        $billed = fn (Fee $fee): bool => (bool) $fee->type?->carriesVat() && (float) $fee->amount > 0;

        foreach ($this->draftLines($fee) as $line) {
            if (! $billed($fee)) {
                $this->takeOff($line);

                continue;
            }

            $document = $line->document;

            if ((float) $line->quantity === 1.0 && (float) $line->unit_price === (float) $before->amount && (float) $line->vat === (float) $before->vat) {
                $line->fill(['unit_price' => $fee->amount, 'vat_code' => TradeDocuments::vatCodeOf($fee), 'vat' => $fee->vat]);
            }
            if ($line->description === TradeDocuments::describe($before)) {
                $line->description = TradeDocuments::describe($fee);
            }
            $line->save();

            // Dated as its one fee was: dated with it still.
            if ($document->date->isSameDay($before->date) && $document->lines()->count() === 1 && $fee->date->gte($document->company->booksOpenFrom())) {
                $document->date = $fee->date;
            }
            $this->documents->total($document);
        }
    }

    /** A fee deleted: off its draft, which goes too when nothing is left on it. */
    public function drop(Fee $fee): void
    {
        foreach ($this->draftLines($fee) as $line) {
            $this->takeOff($line);
        }
    }

    /**
     * The invoice each fee is on, a draft too, with what is still owed on it: fee id => invoice.
     *
     * @param  Collection<int, Fee>  $fees
     * @return Collection<int, TradeDocument>
     */
    public function of(Collection $fees): Collection
    {
        $lines = TradeDocumentLine::query()->whereIn('fee_id', $fees->pluck('id')->all())->whereHas('document', $this->live(...))->get(['fee_id', 'trade_document_id']);
        $invoices = TradeDocument::query()->withOpen()->whereKey($lines->pluck('trade_document_id')->all())->get()->keyBy('id');

        return $lines->mapWithKeys(fn (TradeDocumentLine $line): array => [$line->fee_id => $invoices->get($line->trade_document_id)]);
    }

    /** The one a fee is on, a draft too, as of(). */
    public function invoiceOf(Fee $fee): ?TradeDocument
    {
        return TradeDocument::query()->withOpen()->tap($this->live(...))
            ->whereHas('lines', fn (Builder $query) => $query->where('fee_id', $fee->getKey()))->first();
    }

    public function lastInvoice(Matter $matter): ?TradeDocument
    {
        return TradeDocument::query()->tap($this->live(...))
            ->where(fn (Builder $query) => $query->where('matter_id', $matter->getKey())->orWhereHas('lines', fn (Builder $lines) => $lines->where('matter_id', $matter->getKey())))
            ->latest('id')->first();
    }

    private function live(Builder $query): void
    {
        $query->where('kind', TradeDocumentKind::INVOICE->value)->where('status', '!=', BookEntryStatus::CANCELLED->value);
    }

    /** @return Collection<int, TradeDocumentLine> */
    private function draftLines(Fee $fee): Collection
    {
        return TradeDocumentLine::query()->where('fee_id', $fee->getKey())
            ->whereHas('document', fn (Builder $query) => $query->where('kind', TradeDocumentKind::INVOICE->value)->where('status', BookEntryStatus::DRAFT->value))
            ->with('document.company')->get();
    }

    private function takeOff(TradeDocumentLine $line): void
    {
        $document = $line->document;
        $line->delete();

        $document->lines()->exists() ? $this->documents->total($document) : $document->delete();
    }
}
