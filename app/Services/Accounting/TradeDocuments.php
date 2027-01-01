<?php

namespace App\Services\Accounting;

use App\Enums\BookEntryStatus;
use App\Enums\FeeType;
use App\Enums\TradeDocumentKind;
use App\Enums\VatCode;
use App\Models\Company;
use App\Models\Fee;
use App\Models\FeeCreditNote;
use App\Models\JournalVoucher;
use App\Models\LedgerAccount;
use App\Models\LetterTemplate;
use App\Models\Party;
use App\Models\TradeDocument;
use App\Models\TradeDocumentLine;
use App\Models\User;
use App\Services\MMS\FeeCreditNotes;
use App\Support\EInvoiceParty;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Tax invoices, suppliers' bills and the notes that reduce them, on their way into the books. A fee is income on the
 * day it is invoiced. An invoice, once issued, is never changed nor cancelled: a credit note reduces it. A bill entered
 * by mistake is cancelled by a voucher that takes its own back.
 */
class TradeDocuments
{
    public function __construct(private readonly Books $books, private readonly JournalVouchers $vouchers) {}

    /** Its totals, from its lines as they are kept. */
    public function total(TradeDocument $document): TradeDocument
    {
        $lines = $document->lines()->get();
        $document->net = round((float) $lines->sum('net'), 2);
        $document->vat = round((float) $lines->sum(fn (TradeDocumentLine $line): float => (float) $line->vat), 2);
        $document->total = round((float) $lines->sum(fn (TradeDocumentLine $line): float => $line->total()), 2);

        // In dirhams line by line, as the ledger has them.
        $rate = $document->isForeign() ? (float) $document->rate : 1.0;
        $inDirhams = $lines->map(fn (TradeDocumentLine $line): array => LinePosting::inDirhams($line, $rate));
        $document->base_net = round((float) $inDirhams->sum(0), 2);
        $document->base_vat = round((float) $inDirhams->sum(1), 2);
        $document->base_total = round((float) $lines->sum(fn (TradeDocumentLine $line): float => LinePosting::totalInDirhams($line, $rate)), 2);
        $document->save();

        return $document;
    }

    /** Numbers it when it is ours, and enters it in the books. */
    public function post(TradeDocument $document, User $by): TradeDocument
    {
        DB::transaction(function () use ($document, $by): void {
            $company = $this->books->lock((int) $document->company_id);
            $fresh = TradeDocument::query()->findOrFail($document->getKey());

            if (! $fresh->isDraft()) {
                throw new RuntimeException(__('This document is :status now. Refresh the page.', ['status' => $fresh->status->getLabel()]));
            }

            $this->total($fresh);
            $this->books->assertOpen($company, $fresh->date);
            $this->assertReady($fresh, $company);

            $sale = $fresh->kind->isSale();

            if ($sale) {
                $fresh->year = (int) $fresh->date->year;
                $fresh->sequence = 1 + (int) TradeDocument::query()
                    ->where('company_id', $company->getKey())->where('kind', $fresh->kind->value)->where('year', $fresh->year)
                    ->max('sequence');
                $fresh->number = $this->number($company, $fresh);
            }

            if ($sale) {
                $fresh->emirate ??= SupplyEmirate::of($fresh->party, $fresh->matter);
                // Printed in the same design when another becomes the usual one.
                $fresh->letter_template_id ??= BookPrint::usual(BookPrint::categoryOf($fresh), (int) $company->getKey())?->getKey();
            }

            $fresh->snapshot = $this->snapshot($company, $fresh->party, $fresh->template);
            $direction = $fresh->kind->reduces() ? -1 : 1;
            $postings = $fresh->lines()->get()->map(fn (TradeDocumentLine $line): array => LinePosting::of($line, $sale, $direction, (int) $fresh->party_id, $fresh->currency, (float) $fresh->rate, $fresh->emirate));
            // A note that takes the last of an invoice takes the last of its dirhams: what rounding left goes with it.
            $rounding = $fresh->credits !== null && JournalVoucher::fils($fresh->total) === JournalVoucher::fils($fresh->credits->openAmount())
                ? round($fresh->credits->openInDirhams() - (float) $fresh->base_total, 2) : 0.0;
            $fresh->base_total = round((float) $fresh->base_total + $rounding, 2);
            $side = $direction * ($sale ? 1 : -1);

            $voucher = $this->vouchers->record(
                $fresh,
                $fresh->kind->voucherKind(),
                $company,
                $fresh->date,
                trim($fresh->kind->getLabel().' '.$fresh->number.' — '.$fresh->party->name.($fresh->description ? ': '.$fresh->description : '')),
                $fresh->number,
                [
                    [
                        'account' => (int) LedgerAccount::system($fresh->kind->controlKey())->getKey(),
                        'amount' => (float) $fresh->base_total * $side,
                        ...($fresh->isForeign() ? ['currency' => $fresh->currency, 'currency_amount' => (float) $fresh->total * $side] : []),
                        'party' => $fresh->party_id,
                        'matter' => $fresh->matter_id,
                        'description' => $fresh->description,
                    ],
                    ...$postings->flatMap(fn (array $posting): array => $posting['ledger'])->all(),
                    ['account' => (int) LedgerAccount::system('exchange_differences')->getKey(), 'amount' => -$rounding * $side],
                ],
                $by,
            );

            foreach ($postings->flatMap(fn (array $posting): array => $posting['vat']) as $vat) {
                $voucher->vatEntries()->create([...$vat, 'company_id' => $company->getKey(), 'date' => $fresh->date->toDateString()]);
            }

            $fresh->journal_voucher_id = $voucher->getKey();
            $fresh->status = BookEntryStatus::POSTED;
            $fresh->posted_by = $by->getKey();
            $fresh->posted_at = now();
            $fresh->save();

            if ($fresh->kind === TradeDocumentKind::CREDIT_NOTE) {
                $this->creditFees($fresh);
            }
        });

        return $document->refresh();
    }

    /**
     * Another template to print it in, with its bank details — of an issued invoice too: neither is a figure of it.
     * None: the usual one.
     */
    public function useTemplate(TradeDocument $document, ?LetterTemplate $template): TradeDocument
    {
        $category = $document->kind->isSale() ? BookPrint::categoryOf($document) : null;

        if ($category === null || ($template !== null && ($template->category !== $category || ($template->company_id !== null && (int) $template->company_id !== (int) $document->company_id)))) {
            throw new RuntimeException(__('This template is not for this document.'));
        }

        $before = $document->template?->name;
        $document->letter_template_id = $template?->getKey();
        $document->setRelation('template', $template);

        if ($document->isPosted() && $document->snapshot !== null) {
            $details = BookPrint::templateOf($document)->bankDetailsFor($document->company);
            $document->snapshot = [...$document->snapshot, 'company' => [...$document->snapshot['company'] ?? [], 'invoice_payment_details' => $details]];
        }

        // Past the guard of an issued one, which is for its figures; told to the log here instead.
        $document->saveQuietly();
        activity()->performedOn($document)->event('updated')
            ->withProperties(['attributes' => ['template' => $template?->name], 'old' => ['template' => $before]])->log('updated');

        return $document;
    }

    /** A bill, or a supplier's note, entered by mistake: its voucher taken back. */
    public function cancel(TradeDocument $document, User $by, CarbonInterface $date, string $reason): TradeDocument
    {
        DB::transaction(function () use ($document, $by, $date, $reason): void {
            $this->books->lock((int) $document->company_id);
            $fresh = TradeDocument::query()->findOrFail($document->getKey());

            if ($fresh->kind->isSale()) {
                throw new RuntimeException(__('An issued tax invoice is not cancelled. Issue a credit note for it.'));
            }
            if (! $fresh->isPosted() || $fresh->voucher === null) {
                throw new RuntimeException(__('Only what is posted can be cancelled.'));
            }
            if ($fresh->creditNotes()->where('status', '!=', BookEntryStatus::CANCELLED->value)->exists()
                || $fresh->moneyLines()->whereHas('entry', fn (Builder $query) => $query->where('status', '!=', BookEntryStatus::CANCELLED->value))->exists()) {
                throw new RuntimeException(__('Something was paid or credited on it. Cancel that first.'));
            }

            $this->vouchers->reverse($fresh->voucher, $by, $date, $reason, bySource: true);
            $fresh->status = BookEntryStatus::CANCELLED;
            $fresh->save();
        });

        return $document->refresh();
    }

    /** A draft of a note reducing an invoice or a bill: its lines to be cut down to what is credited. */
    public function draftCredit(TradeDocument $document): TradeDocument
    {
        if (! $document->isPosted() || $document->kind->reduces()) {
            throw new RuntimeException(__('Only a posted invoice or bill can be credited.'));
        }

        return DB::transaction(function () use ($document): TradeDocument {
            $note = TradeDocument::create([
                // At the invoice's own rate: it takes back what was entered.
                ...$document->only(['company_id', 'party_id', 'matter_id', 'currency', 'rate', 'emirate']),
                'kind' => $document->kind->reducedBy(),
                'date' => now()->toDateString(),
                'credits_id' => $document->getKey(),
            ]);

            foreach ($document->lines as $line) {
                $note->lines()->create($line->only(['ledger_account_id', 'trade_item_id', 'matter_id', 'fee_id', 'description', 'quantity', 'unit_price', 'vat_code', 'vat', 'vat_recoverable', 'position']));
            }

            return $this->total($note);
        });
    }

    /**
     * Fees of the office not on an invoice yet, nor taken as income when they were collected.
     *
     * @return Builder<Fee>
     */
    public function feesToInvoice(Company $company): Builder
    {
        return Fee::query()
            ->whereIn('fees.type', array_map(fn (FeeType $type): string => $type->value, array_filter(FeeType::cases(), fn (FeeType $type): bool => $type->carriesVat())))
            ->where('fees.amount', '>', 0)
            ->where('fees.date', '>=', $company->booksOpenFrom()?->toDateString() ?? '9999-12-31')
            ->whereNotIn('fees.id', $this->invoicedFees())
            ->whereNotIn('fees.id', MoneyEntries::recordedLines()->whereNotNull('money_lines.fee_id')->select('money_lines.fee_id'));
    }

    /**
     * A draft invoice of fees, each a line with the fee's own amount and VAT.
     *
     * @param  Collection<int, Fee>  $fees
     */
    public function draftFromFees(Company $company, Collection $fees, Party $customer, CarbonInterface $date, ?CarbonInterface $due = null): TradeDocument
    {
        return DB::transaction(function () use ($company, $fees, $customer, $date, $due): TradeDocument {
            $this->books->lock((int) $company->getKey());

            if ($fees->isEmpty() || $this->feesToInvoice($company)->whereKey($fees->pluck('id')->all())->count() !== $fees->count()) {
                throw new RuntimeException(__('A fee chosen is already on an invoice, already recorded as income, or dated before the books start.'));
            }

            $matters = $fees->pluck('matter_id')->unique();
            $document = TradeDocument::create([
                'company_id' => $company->getKey(),
                'kind' => TradeDocumentKind::INVOICE,
                'party_id' => $customer->getKey(),
                'matter_id' => $matters->count() === 1 ? $matters->first() : null,
                'date' => $date->toDateString(),
                'due_date' => $due?->toDateString(),
            ]);

            foreach ($fees->values() as $position => $fee) {
                $document->lines()->create([
                    'ledger_account_id' => self::incomeAccountOf($fee)->getKey(),
                    'matter_id' => $fee->matter_id,
                    'fee_id' => $fee->getKey(),
                    'description' => self::describe($fee),
                    'unit_price' => $fee->amount,
                    'vat_code' => self::vatCodeOf($fee),
                    'vat' => $fee->vat,
                    'position' => $position,
                ]);
            }

            return $this->total($document);
        });
    }

    /** The posted invoice a fee is on; null when none. */
    public function invoiceOf(Fee $fee): ?TradeDocument
    {
        return TradeDocument::query()->posted()
            ->where('kind', TradeDocumentKind::INVOICE->value)
            ->whereHas('lines', fn (Builder $query) => $query->where('fee_id', $fee->getKey()))
            ->first();
    }

    /** The draft invoice a fee is on; null when none. */
    public function draftOf(Fee $fee): ?TradeDocument
    {
        return TradeDocument::query()->where('status', BookEntryStatus::DRAFT->value)
            ->where('kind', TradeDocumentKind::INVOICE->value)
            ->whereHas('lines', fn (Builder $query) => $query->where('fee_id', $fee->getKey()))
            ->first();
    }

    /** A credit note added to an invoiced fee on its matter: a draft of the invoice's, for the accountant to issue. */
    public function draftFromFeeNote(FeeCreditNote $note): ?TradeDocument
    {
        $invoice = $note->fee ? $this->invoiceOf($note->fee) : null;
        $line = $invoice?->lines->firstWhere('fee_id', $note->fee_id);

        if ($line === null) {
            return null;
        }

        return DB::transaction(function () use ($note, $invoice, $line): TradeDocument {
            $document = new TradeDocument([
                ...$invoice->only(['company_id', 'party_id', 'currency', 'rate', 'emirate']),
                'kind' => TradeDocumentKind::CREDIT_NOTE,
                'matter_id' => $note->matter_id,
                'date' => $note->date->toDateString(),
                'credits_id' => $invoice->getKey(),
                'description' => $note->reason,
            ]);
            $document->fee_credit_note_id = $note->getKey();
            $document->save();
            $document->lines()->create([
                ...$line->only(['ledger_account_id', 'trade_item_id', 'matter_id', 'fee_id', 'description', 'vat_code']),
                'unit_price' => $note->basic,
                'vat' => $note->vat,
            ]);

            return $this->total($document);
        });
    }

    /** The invoice's credit note a fee's was drafted as; null when none. */
    public function documentOf(FeeCreditNote $note): ?TradeDocument
    {
        return TradeDocument::query()->where('fee_credit_note_id', $note->getKey())->first();
    }

    /** The account a fee is income of: its matter type's own, or the usual one. */
    public static function incomeAccountOf(Fee $fee): LedgerAccount
    {
        $ofType = $fee->matter()->withTrashed()->first()?->type?->income_account_id;

        return ($ofType ? LedgerAccount::query()->postable()->find($ofType) : null)
            ?? LedgerAccount::system($fee->type === FeeType::OTHER ? 'other_fee_income' : 'fee_income');
    }

    public static function vatCodeOf(Fee $fee): VatCode
    {
        return (float) $fee->vat !== 0.0 ? VatCode::STANDARD : VatCode::OUT_OF_SCOPE;
    }

    /** What a fee's line of an invoice says. */
    public static function describe(Fee $fee): string
    {
        $matter = $fee->matter()->withTrashed()->first();
        $label = (string) $fee->type->getLabel();

        return $label.($matter ? ' — '.__('Matter').' '.$matter->year.'/'.$matter->number : '').($fee->description ? "\n".$fee->description : '');
    }

    /** The ids of the fees on an invoice, a draft's too. */
    private function invoicedFees(): Builder
    {
        return TradeDocumentLine::query()
            ->whereNotNull('fee_id')
            ->whereHas('document', fn (Builder $query) => $query->where('kind', TradeDocumentKind::INVOICE->value)->where('status', '!=', BookEntryStatus::CANCELLED->value))
            ->select('fee_id');
    }

    /** A credit note issued here on an invoiced fee: the fee reduced on its matter too, as a note added there would. */
    private function creditFees(TradeDocument $document): void
    {
        if ($document->feeCreditNote !== null) {
            $document->feeCreditNote->update(['number' => $document->number, 'date' => $document->date]);

            return;
        }

        foreach ($document->lines()->whereNotNull('fee_id')->get() as $line) {
            $fee = Fee::query()->find($line->fee_id);

            if ($fee === null) {
                continue;
            }
            if ($line->total() > $fee->total + 0.005) {
                throw new RuntimeException(__('The fee on its matter is less than what is credited: :fee.', ['fee' => $line->description]));
            }

            app(FeeCreditNotes::class)->add($fee, [
                'amount' => $line->total(),
                'is_vat_included' => true,
                'number' => $document->number,
                'date' => $document->date->toDateString(),
                'reason' => $document->description,
            ], fromBooks: true);
        }
    }

    private function assertReady(TradeDocument $document, Company $company): void
    {
        $sale = $document->kind->isSale();
        $lines = $document->lines()->with('account')->get();
        $problems = $lines->values()->map(fn (TradeDocumentLine $line, int $index): ?string => LinePosting::problem($line, $index + 1, true, $sale ? 0.05 : 1.0))->filter()->values()->all();

        if ($lines->isEmpty() || JournalVoucher::fils($document->total) <= 0) {
            $problems[] = __('Its total must be above zero.');
        }
        if ($sale && (float) $document->vat !== 0.0 && blank($company->trn)) {
            $problems[] = __('Enter the tax registration number of :company first (Human Resources → Companies).', ['company' => $company->displayName()]);
        }

        if ($document->isForeign() && (float) $document->rate <= 0) {
            $problems[] = __('Enter what one :currency is in dirhams.', ['currency' => $document->currency]);
        }
        if ($document->isForeign() && $lines->contains(fn (TradeDocumentLine $line): bool => $line->fee_id !== null)) {
            $problems[] = __('The fees of a matter are in dirhams: their invoice is too.');
        }

        if (! $sale) {
            if (blank($document->number)) {
                $problems[] = __('Enter the number the supplier gave it.');
            } elseif (TradeDocument::query()->whereKeyNot($document->getKey())
                ->where($document->only(['company_id', 'party_id', 'number']))->where('kind', $document->kind->value)
                ->where('status', '!=', BookEntryStatus::CANCELLED->value)->exists()) {
                $problems[] = __('A document of this supplier with the number :number is already entered.', ['number' => $document->number]);
            }
        }

        if ($document->kind === TradeDocumentKind::CREDIT_NOTE && blank($document->description)) {
            $problems[] = __('Enter why it is credited: it is printed on the note.');
        }
        if ($document->kind->reduces()) {
            $credited = $document->credits;

            if ($credited === null || ! $credited->isPosted() || (int) $credited->company_id !== (int) $document->company_id || (int) $credited->party_id !== (int) $document->party_id) {
                $problems[] = __('A credit note is on a posted invoice or bill of the same party.');
            } elseif ($credited->currency !== $document->currency || (float) $credited->rate !== (float) $document->rate) {
                $problems[] = __('A credit note is in the currency of what it reduces, at the same rate.');
            } elseif (JournalVoucher::fils($document->total) + JournalVoucher::fils($credited->creditNotes()->posted()->sum('total')) > JournalVoucher::fils($credited->total)) {
                $problems[] = __('It is more than what is left to credit on :number.', ['number' => $credited->displayNumber()]);
            } elseif ($document->date->lt($credited->date)) {
                $problems[] = __('A credit note is not dated before what it reduces.');
            }
        }

        if ($problems !== []) {
            throw new RuntimeException(implode(' ', $problems));
        }
    }

    /** "JP27-001"; a credit note, "JP27-CN001". */
    private function number(Company $company, TradeDocument $document): string
    {
        // One of the test period is no tax invoice, and says so wherever it goes.
        return ($document->date->lt($company->books_start_on) ? 'TEST-' : '').sprintf('%s%02d-%s%03d', $company->invoice_prefix ?: 'INV', $document->year % 100, $document->kind === TradeDocumentKind::CREDIT_NOTE ? 'CN' : '', $document->sequence);
    }

    /** Both sides as they are today: an issued invoice reads the same after either moves or is renamed. */
    private function snapshot(Company $company, Party $party, ?LetterTemplate $template): array
    {
        return [
            'company' => [...$company->invoiceDetails(), 'invoice_payment_details' => $template?->bankDetailsFor($company) ?? $company->invoice_payment_details, 'e_invoice' => EInvoiceParty::ofCompany($company)],
            'party' => ['name' => $party->legal_name ?: $party->name, 'name_en' => $party->name_en, 'trn' => $party->trn, 'address' => $party->address, 'e_invoice' => EInvoiceParty::ofParty($party)],
        ];
    }
}
