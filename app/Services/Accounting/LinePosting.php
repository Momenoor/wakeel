<?php

namespace App\Services\Accounting;

use App\Enums\VatCode;
use App\Models\LedgerAccount;
use App\Models\MoneyLine;
use App\Models\TradeDocumentLine;
use App\Models\VatEntry;
use App\Support\Vat;

/** What a line of an invoice, a bill, a receipt or a payment does to the ledger and to the VAT — in one place for all four. */
final class LinePosting
{
    /**
     * @param  int  $direction  1, or -1 on a note that reduces an invoice or a bill
     * @return array{ledger: list<array<string, mixed>>, vat: list<array<string, mixed>>} for JournalVouchers::record() and VatEntry
     */
    public static function of(TradeDocumentLine|MoneyLine $line, bool $sale, int $direction, ?int $partyId): array
    {
        $net = (float) $line->net * $direction;
        $vat = (float) $line->vat * $direction;
        $code = $line->vat_code;
        $about = ['party' => $partyId, 'matter' => $line->matter_id, 'description' => $line->description];
        $vatRow = fn (string $side): array => ['side' => $side, 'code' => $code, 'net' => $net, 'vat' => $vat, 'party_id' => $partyId, 'description' => mb_substr((string) $line->description, 0, 255)];
        $account = fn (string $key): int => (int) LedgerAccount::system($key)->getKey();

        if ($sale) {
            return [
                'ledger' => [
                    [...$about, 'account' => $line->ledger_account_id, 'amount' => -$net],
                    ...($vat !== 0.0 ? [[...$about, 'account' => $account('vat_payable'), 'amount' => -$vat]] : []),
                ],
                'vat' => $code === VatCode::OUT_OF_SCOPE ? [] : [$vatRow(VatEntry::OUTPUT)],
            ];
        }

        $recovered = $code->hasVat() && $line->vat_recoverable;
        $ledger = [[...$about, 'account' => $line->ledger_account_id, 'amount' => $net + ($recovered ? 0.0 : $vat)]];

        if ($recovered && $vat !== 0.0) {
            $ledger[] = [...$about, 'account' => $account('vat_recoverable'), 'amount' => $vat];
        }
        if ($code === VatCode::REVERSE_CHARGE && $vat !== 0.0) {
            // Owed to the tax authority by the office itself, not to the supplier.
            $ledger[] = [...$about, 'account' => $account('vat_payable'), 'amount' => -$vat];
        }

        return [
            'ledger' => $ledger,
            'vat' => [
                ...($code === VatCode::REVERSE_CHARGE ? [$vatRow(VatEntry::OUTPUT)] : []),
                ...($recovered ? [$vatRow(VatEntry::INPUT)] : []),
            ],
        ];
    }

    /**
     * What is wrong with a line, in words; null when nothing is.
     *
     * @param  float  $tolerance  how far its VAT may be from the rate: a rounding, a supplier's own arithmetic
     */
    public static function problem(TradeDocumentLine|MoneyLine $line, int $number, bool $hasParty, float $tolerance): ?string
    {
        $account = $line->account;
        $which = ['line' => $number];

        return match (true) {
            $account === null => __('Line :line needs an account.', $which),
            $account->is_group || ! $account->is_active => __('Line :line: nothing can be posted to :account.', [...$which, 'account' => $account->label()]),
            $account->needs_party && ! $hasParty => __('Line :line: :account needs the party it is about.', [...$which, 'account' => $account->label()]),
            // A fee's or a collection's VAT is as it was split there.
            $line->fee_id === null && abs((float) $line->vat - $line->vat_code->vatOn((float) $line->net)) > $tolerance => __('Line :line: its VAT is not :rate% of its amount.', [...$which, 'rate' => (string) Vat::rate()]),
            default => null,
        };
    }
}
