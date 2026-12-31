<?php

namespace App\Services\Accounting;

use App\Enums\VatCode;
use App\Models\Company;
use App\Models\Party;
use App\Models\VatEntry;
use App\Support\PartyNames;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * QuickBooks' VAT Detail Report, for a first VAT return that began before the books: its sales and expenses of those
 * days on the return, as VatReturns::addFromBefore() adds one by hand.
 */
class QuickBooksVat
{
    public function __construct(private readonly QuickBooksImport $import, private readonly VatReturns $returns) {}

    /**
     * What it has: VAT on sales, VAT on purchases, and amounts put on the VAT account with no VAT code — VAT received
     * with fees when in, a payment to the tax authority when out and in the authority's own name.
     *
     * @return array{entries: Collection<int, array{side: string, net: float, vat: float, date: Carbon, description: string, party: string|null, emirate: string|null}>, payments: float}
     */
    public function read(string $path): array
    {
        $entries = collect();
        $payments = 0.0;

        foreach ($this->import->rows($path, ['Trans no', 'VAT Return Line', 'Net Amount', 'Amount Difference', 'Source Name', 'Memo']) as $row) {
            $amount = round((float) $row['Amount Difference'], 2);
            $line = strtolower($row['VAT Return Line']);
            $unassigned = str_starts_with($line, 'unassigned');

            // "Sales" and "Purchases" are the amounts before the VAT, which its own rows have too.
            if ($amount === 0.0 || (! $unassigned && ! in_array($line, ['vat on sales', 'vat on purchases'], true))) {
                continue;
            }
            if ($unassigned && $amount < 0 && $row['Source Name'] === ($row['Name'] ?? null)) {
                $payments -= $amount;

                continue;
            }

            $date = self::day($row['Date'] ?? '');
            $sale = $unassigned ? $amount > 0 : $line === 'vat on sales';
            $vat = $unassigned ? abs($amount) : $amount;
            $entries[] = [
                'side' => $sale ? VatEntry::OUTPUT : VatEntry::INPUT,
                'net' => $unassigned ? self::before($vat) : round(abs((float) $row['Net Amount']) * ($amount < 0 ? -1 : 1), 2),
                'vat' => $vat,
                'date' => $date,
                'description' => mb_substr(implode(' — ', array_filter([$row['Num'] ?? '', $unassigned ? $row['Memo'] : $row['Source Name']])) ?: ($row['Type'] ?? 'QuickBooks'), 0, 255),
                'party' => $unassigned ? null : ($row['Source Name'] ?: null),
                'emirate' => self::emirateIn($row['Memo']),
            ];
        }

        if ($entries->isEmpty()) {
            throw new RuntimeException(__('No VAT was found in this file.'));
        }

        return ['entries' => $entries, 'payments' => round($payments, 2)];
    }

    /**
     * On the first return, in place of all that was added to it from before the books.
     *
     * @param  Collection<int, array<string, mixed>>  $entries
     * @return array{added: int, outside: int} those of other days are left out
     */
    public function bringIn(Company $company, Collection $entries): array
    {
        $start = $company->books_start_on ?? throw new RuntimeException(__('The books of this company are not open yet.'));
        $from = $this->returns->periodOf($company, $start)[0];
        $within = $entries->filter(fn (array $entry): bool => $entry['date']->gte($from) && $entry['date']->lt($start));

        if ($within->isEmpty()) {
            throw new RuntimeException(__('Nothing in this file is of the first return\'s days before the books start. Check the periods under "Change the periods".'));
        }

        DB::transaction(function () use ($company, $within, $start): void {
            VatEntry::query()->where('company_id', $company->getKey())->whereNull('journal_voucher_id')->whereNull('vat_return_id')
                ->where('date', '<', $start->toDateString())->delete();

            foreach ($within as $entry) {
                $party = $entry['party'] === null ? null : Party::query()->whereNull('parent_id')->where('name_key', PartyNames::key($entry['party']))->orderBy('id')->first();

                $this->returns->addFromBefore($company, $entry['side'], VatCode::STANDARD, $entry['net'], $entry['vat'], $entry['date'], $entry['description'],
                    $entry['emirate'] ?? SupplyEmirate::of($party, null))->update(['party_id' => $party?->getKey()]);
            }
        });

        return ['added' => $within->count(), 'outside' => $entries->count() - $within->count()];
    }

    /** A cell's day: written as a date, or as the number Excel keeps for one. */
    private static function day(string $cell): Carbon
    {
        return match (true) {
            preg_match('/^\d{4}-\d{2}-\d{2}$/', $cell) === 1 => Carbon::parse($cell),
            is_numeric($cell) => Carbon::create(1899, 12, 30)->addDays((int) $cell),
            default => throw new RuntimeException(__('A line of this file has no date.')),
        };
    }

    /** What 5% is of: received whole, so a round sum with it where the fils allow. */
    private static function before(float $vat): float
    {
        $whole = round($vat * 21);

        return abs($whole - $vat * 21) <= 0.21 ? round($whole - $vat, 2) : round($vat * 20, 2);
    }

    /** The emirate of the court a memo names: "Dubai Court Case#…", "AD Court Case#…", RDC being Dubai's rental disputes centre. */
    private static function emirateIn(string $memo): ?string
    {
        foreach (['dubai' => '/\b(dubai|rdc)\b/i', 'abu_dhabi' => '/\b(abu ?dhabi|ad court)\b/i', 'sharjah' => '/\bsharjah\b/i', 'ajman' => '/\bajman\b/i'] as $emirate => $names) {
            if (preg_match($names, $memo) === 1) {
                return $emirate;
            }
        }

        return null;
    }
}
