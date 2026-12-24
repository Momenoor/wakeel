<?php

namespace App\Services\MMS;

use App\Enums\TradeDocumentKind;
use App\Models\Fee;
use App\Models\FeeCreditNote;
use App\Models\TradeDocument;
use App\Services\Accounting\TradeDocuments;
use App\Support\Vat;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * A credit note on a fee, added or deleted: the fee reduced by it — its basic amount and its VAT, split as the
 * fee's VAT is (none on a fee VAT does not apply to) — and given back when it goes. The fee is what everything
 * else reads (the matter's totals, the VAT, its paid status, the incentive), so nothing else has to know of
 * credit notes; its incentive already paid, the change is settled in the next calculation (IncentiveReversals,
 * from Fee's own update).
 */
class FeeCreditNotes
{
    /**
     * @param  array{amount: float|int|string, is_vat_included?: bool, number?: ?string, date: mixed, reason?: ?string}  $data
     * @param  bool  $fromBooks  written by a credit note issued in Accounting: none is drafted there again
     */
    public function add(Fee $fee, array $data, bool $fromBooks = false): FeeCreditNote
    {
        $entered = round((float) $data['amount'], 2);
        $split = self::withVat($fee)
            ? Vat::split($entered, (bool) ($data['is_vat_included'] ?? true))
            : ['basic' => $entered, 'vat' => 0.0, 'total' => $entered];

        if ($entered <= 0 || $split['total'] - $fee->total > 0.005) {
            throw ValidationException::withMessages(['amount' => __('A credit note can take off at most the fee\'s total, :total.', ['total' => number_format($fee->total, 2)])]);
        }

        return DB::transaction(function () use ($fee, $data, $split, $fromBooks): FeeCreditNote {
            $note = FeeCreditNote::create([
                'fee_id' => $fee->getKey(),
                'matter_id' => $fee->matter_id,
                'number' => $data['number'] ?? null,
                'date' => $data['date'],
                'basic' => $split['basic'],
                'vat' => $split['vat'],
                'fee_amount_before' => (float) $fee->amount,
                'fee_vat_before' => (float) $fee->vat,
                'reason' => $data['reason'] ?? null,
            ]);

            $fee->creditedBy = $note;
            $fee->update([
                'amount' => round((float) $fee->amount - $split['basic'], 2),
                'vat' => round((float) $fee->vat - $split['vat'], 2),
            ]);
            $fee->creditedBy = null;
            $fee->updateStatus();

            // On a tax invoice: its credit note drafted in Accounting, for the accountant to issue.
            if (! $fromBooks) {
                app(TradeDocuments::class)->draftFromFeeNote($note);
            }

            return $note;
        });
    }

    /**
     * Whether a credit note on the fee takes VAT off it too: a fee that has VAT — not one VAT does not apply to,
     * nor a fee of before kept without it.
     */
    public static function withVat(Fee $fee): bool
    {
        return (bool) $fee->type?->carriesVat() && ! $fee->is_vat_exempt && (float) $fee->vat > 0;
    }

    /** Whether it can be deleted: not once the invoice's credit note was issued for it (Accounting). */
    public static function canRemove(FeeCreditNote $note): bool
    {
        return app(TradeDocuments::class)->documentOf($note)?->isDraft() ?? ! TradeDocument::query()
            ->where('kind', TradeDocumentKind::CREDIT_NOTE->value)
            ->whereNotNull('number')->where('number', $note->number)
            ->whereHas('lines', fn ($query) => $query->where('fee_id', $note->fee_id))
            ->exists();
    }

    /** Entered by mistake: deleted, the fee given back what it took off (its incentive paid: paid back too). */
    public function remove(FeeCreditNote $note): void
    {
        if (! self::canRemove($note)) {
            throw new RuntimeException(__('Its tax credit note was issued in Accounting: it can no longer be deleted.'));
        }

        DB::transaction(function () use ($note): void {
            app(TradeDocuments::class)->documentOf($note)?->delete();
            $fee = $note->fee;

            if ($fee) {
                $fee->update([
                    'amount' => round((float) $fee->amount + (float) $note->basic, 2),
                    'vat' => round((float) $fee->vat + (float) $note->vat, 2),
                ]);
                $fee->updateStatus();
            }

            $note->delete();
        });
    }
}
