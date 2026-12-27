<?php

namespace App\Services\Accounting;

use App\Enums\JournalVoucherKind;
use App\Enums\MoneyEntryKind;
use App\Enums\MoneyMethod;
use App\Enums\VatCode;
use App\Models\Company;
use App\Models\JournalLine;
use App\Models\LedgerAccount;
use App\Models\MoneyEntry;
use App\Models\User;
use App\Models\VatEntry;
use App\Models\VatReturn;
use App\Support\Dates;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * A company's VAT, period by period, in the boxes of the tax authority's return (VAT 201). A return takes every entry
 * dated until its end and on no return yet: one posted late into a period filed already is on the next.
 */
class VatReturns
{
    /** Days after a period's end by which its return is filed and paid. */
    public const DUE_DAYS = 28;

    public function __construct(private readonly Books $books, private readonly JournalVouchers $vouchers, private readonly MoneyEntries $money) {}

    /** The period a day is in. @return array{Carbon, Carbon} its first day and its last */
    public function periodOf(Company $company, CarbonInterface $day): array
    {
        $length = max(1, (int) $company->vat_period_months);
        $offset = max(1, (int) $company->vat_first_month) - 1;
        $months = $day->year * 12 + $day->month - 1 - $offset;
        $start = $months - $months % $length + $offset;
        $from = Carbon::create(intdiv($start, 12), $start % 12 + 1, 1)->startOfDay();

        return [$from, $from->copy()->addMonths($length)->subDay()];
    }

    /** The periods from the one the books started in until today's, the latest first: end => "from – until". @return array<string, array{Carbon, Carbon}> */
    public function periods(Company $company): array
    {
        if ($company->books_start_on === null) {
            return [];
        }

        $periods = [];
        [$from, $until] = $this->periodOf($company, $company->books_start_on);

        do {
            $periods[$until->toDateString()] = [$from, $until];
            [$from, $until] = $this->periodOf($company, $until->copy()->addDay());
        } while ($from->lte(now()));

        return array_reverse($periods, true);
    }

    public function filed(Company $company, CarbonInterface $until): ?VatReturn
    {
        return VatReturn::query()->where('company_id', $company->getKey())->whereDate('ends_on', $until->toDateString())->first();
    }

    /** What is on a period's return: as it was filed, or as it would be today. @return Builder<VatEntry> */
    public function entries(Company $company, CarbonInterface $until): Builder
    {
        $filed = $this->filed($company, $until);

        return VatEntry::query()
            ->where('vat_entries.company_id', $company->getKey())
            ->when(
                $filed,
                fn (Builder $query) => $query->where('vat_return_id', $filed->getKey()),
                fn (Builder $query) => $query->whereNull('vat_return_id')->where('vat_entries.date', '<', $until->copy()->addDay()->toDateString()),
            );
    }

    /**
     * The boxes of the return, by their numbers on the form: net and VAT.
     *
     * @return array<string, array{net: float, vat: float}>
     */
    public function boxes(Company $company, CarbonInterface $until): array
    {
        $sums = $this->entries($company, $until)
            ->toBase()
            ->selectRaw('side, code, SUM(net) as net, SUM(vat) as vat')
            ->groupBy('side', 'code')
            ->get()
            ->keyBy(fn (object $row): string => $row->side.'.'.$row->code);

        $box = fn (string $key): array => ['net' => round((float) ($sums[$key]->net ?? 0), 2), 'vat' => round((float) ($sums[$key]->vat ?? 0), 2)];
        $sum = fn (array ...$boxes): array => ['net' => round(array_sum(array_column($boxes, 'net')), 2), 'vat' => round(array_sum(array_column($boxes, 'vat')), 2)];

        $standard = $this->entries($company, $until)
            ->where('side', VatEntry::OUTPUT)->where('code', VatCode::STANDARD->value)
            ->toBase()
            ->selectRaw('emirate, SUM(net) as net, SUM(vat) as vat')
            ->groupBy('emirate')
            ->get()
            ->groupBy(fn (object $row): string => self::boxOf($row->emirate));
        $byEmirate = collect(array_keys(Company::EMIRATES))->mapWithKeys(fn (string $emirate): array => [self::boxOf($emirate) => [
            'net' => round((float) ($standard->get(self::boxOf($emirate))?->sum('net') ?? 0), 2),
            'vat' => round((float) ($standard->get(self::boxOf($emirate))?->sum('vat') ?? 0), 2),
        ]])->all();

        $boxes = [
            ...$byEmirate,
            '3' => $box(VatEntry::OUTPUT.'.'.VatCode::REVERSE_CHARGE->value),
            '4' => $box(VatEntry::OUTPUT.'.'.VatCode::ZERO->value),
            '5' => $box(VatEntry::OUTPUT.'.'.VatCode::EXEMPT->value),
        ];
        $boxes['8'] = $sum(...array_values($boxes));
        $boxes['9'] = $box(VatEntry::INPUT.'.'.VatCode::STANDARD->value);
        $boxes['10'] = $box(VatEntry::INPUT.'.'.VatCode::REVERSE_CHARGE->value);
        $boxes['11'] = $sum($boxes['9'], $boxes['10']);
        $boxes['12'] = ['net' => 0.0, 'vat' => $boxes['8']['vat']];
        $boxes['13'] = ['net' => 0.0, 'vat' => $boxes['11']['vat']];
        $boxes['14'] = ['net' => 0.0, 'vat' => round($boxes['12']['vat'] - $boxes['13']['vat'], 2)];

        return $boxes;
    }

    /** An emirate's line of box 1, by the form's order: 1a Abu Dhabi, 1b Dubai … */
    private static function boxOf(?string $emirate): string
    {
        $emirates = array_keys(Company::EMIRATES);

        return '1'.chr(ord('a') + (int) array_search(in_array($emirate, $emirates, true) ? $emirate : SupplyEmirate::DEFAULT, $emirates, true));
    }

    /** @return array<string, string> what each box is, as the form names it and in its order */
    public static function labels(): array
    {
        return [
            ...collect(array_keys(Company::EMIRATES))->mapWithKeys(fn (string $emirate): array => [self::boxOf($emirate) => __('Standard rated supplies in :emirate', ['emirate' => SupplyEmirate::label($emirate)])])->all(),
            '3' => __('Supplies subject to the reverse charge provisions'),
            '4' => __('Zero rated supplies'),
            '5' => __('Exempt supplies'),
            '8' => __('Totals of sales'),
            '9' => __('Standard rated expenses'),
            '10' => __('Expenses subject to the reverse charge provisions'),
            '11' => __('Totals of expenses'),
            '12' => __('Total value of due tax for the period'),
            '13' => __('Total value of recoverable tax for the period'),
            '14' => __('Payable tax for the period'),
        ];
    }

    /** Filed, or by when it is to be; and what of its period is not in Wakeel. */
    public function standing(Company $company, CarbonInterface $until): string
    {
        if ($filed = $this->filed($company, $until)) {
            $owed = $this->owed($filed);

            return __('Filed on :date', ['date' => Dates::date($filed->filed_on)]).($filed->reference ? ' — '.$filed->reference : '')
                .((float) $filed->payable <= 0 ? '' : '. '.($owed > 0 ? __('Still to pay: :amount.', ['amount' => number_format($owed, 2)]) : __('Paid, or its payment is prepared.')));
        }

        [$from, $until] = $this->periodOf($company, $until);

        return __('To be filed and paid by :date.', ['date' => Dates::date($until->copy()->addDays(self::DUE_DAYS))])
            .($from->lt($company->books_start_on) ? ' '.__('The books start on :date: add the figures from :from until then by "Add from before the books".', ['date' => Dates::date($company->books_start_on), 'from' => Dates::date($from)]) : '');
    }

    /** The boxes as the form has them, a row each: as filed, or as they would be today. @return list<array{box: string, name: string, net: ?float, vat: float, total: bool}> */
    public function rows(Company $company, CarbonInterface $until): array
    {
        $boxes = $this->filed($company, $until)?->boxes ?? $this->boxes($company, $until);

        // One filed before the emirates were told apart: all under the company's own.
        if (isset($boxes['1'])) {
            $boxes[self::boxOf($company->emirate)] = $boxes['1'];
        }

        // In the form's order: the database keeps a filed one's in its own.
        return collect(self::labels())->intersectByKeys($boxes)->map(fn (string $name, int|string $number): array => [
            'box' => (string) $number,
            'name' => $name,
            // The last three are of the tax alone.
            'net' => (int) $number >= 12 ? null : (float) $boxes[$number]['net'],
            'vat' => (float) $boxes[$number]['vat'],
            'total' => in_array((string) $number, ['8', '11', '14'], true),
        ])->values()->all();
    }

    /** Whether its periods can still be changed: a return filed is of the periods it was filed in. */
    public function periodsAreSet(Company $company): bool
    {
        return VatReturn::query()->where('company_id', $company->getKey())->exists();
    }

    /** How often it files, and from which month: as its registration certificate says. */
    public function changePeriods(Company $company, int $months, int $firstMonth): void
    {
        if ($this->periodsAreSet($company)) {
            throw new RuntimeException(__('A return is filed already in these periods. Take back its filing to change them.'));
        }

        $company->update(['vat_period_months' => $months === 1 ? 1 : 3, 'vat_first_month' => $months === 1 ? 1 : min(3, max(1, $firstMonth))]);
    }

    /**
     * A figure of a period that began before the books did: on the return, and in the opening balances — so on no
     * voucher of its own.
     */
    public function addFromBefore(Company $company, string $side, VatCode $code, float $net, float $vat, CarbonInterface $date, string $description, ?string $emirate = null): VatEntry
    {
        if ($company->books_start_on === null || $date->gte($company->books_start_on)) {
            throw new RuntimeException(__('Only figures dated before the books start are added by hand.'));
        }
        if ($date->lt($this->periodOf($company, $company->books_start_on)[0])) {
            throw new RuntimeException(__('That is before the first return made here.'));
        }
        if ($this->filed($company, $this->periodOf($company, $company->books_start_on)[1])) {
            throw new RuntimeException(__('The first return is already filed.'));
        }

        return VatEntry::create([
            'company_id' => $company->getKey(),
            'side' => $side,
            'code' => $code,
            'emirate' => $side === VatEntry::OUTPUT ? ($emirate ?? SupplyEmirate::DEFAULT) : null,
            'net' => $net,
            'vat' => $code->hasVat() ? $vat : 0,
            'date' => $date->toDateString(),
            'description' => $description,
        ]);
    }

    /** Records that a period's return was filed: its entries kept on it, and what is to be paid moved to one account. */
    public function file(Company $company, CarbonInterface $until, CarbonInterface $filedOn, ?string $reference, User $by): VatReturn
    {
        return DB::transaction(function () use ($company, $until, $filedOn, $reference, $by): VatReturn {
            $company = $this->books->lock((int) $company->getKey());
            [$from, $until] = $this->periodOf($company, $until);

            if ($until->isFuture() || $until->isToday()) {
                throw new RuntimeException(__('This period has not ended yet.'));
            }
            if ($this->filed($company, $until)) {
                throw new RuntimeException(__('The return of this period is already filed.'));
            }

            $this->books->assertNoTrial($company);

            $before = $from->copy()->subDay();
            if ($before->gte($company->books_start_on) && ! $this->filed($company, $before)) {
                throw new RuntimeException(__('File the return of the period before it first.'));
            }
            if (($waiting = $this->books->waiting($company, $until)) > 0) {
                throw new RuntimeException(__(':count vouchers, invoices, bills, receipts or payments of this period are not posted yet. Post or delete them first.', ['count' => $waiting]));
            }

            $boxes = $this->boxes($company, $until);
            // From before the books: in what was owed when they opened, all on the one account.
            $fromBefore = fn (string $side): float => (float) $this->entries($company, $until)->whereNull('journal_voucher_id')->where('side', $side)->sum('vat');
            $output = $boxes['12']['vat'];
            $input = $boxes['13']['vat'];
            $inputBefore = $fromBefore(VatEntry::INPUT);

            $return = VatReturn::create([
                'company_id' => $company->getKey(),
                'starts_on' => $from->toDateString(),
                'ends_on' => $until->toDateString(),
                'boxes' => $boxes,
                'payable' => $boxes['14']['vat'],
                'filed_on' => $filedOn->toDateString(),
                'reference' => $reference,
                'filed_by' => $by->getKey(),
            ]);

            VatEntry::query()->where('company_id', $company->getKey())->whereNull('vat_return_id')
                ->where('date', '<', $until->copy()->addDay()->toDateString())
                ->update(['vat_return_id' => $return->getKey()]);

            if ($output !== 0.0 || $input !== 0.0) {
                $name = __('VAT return :from – :until', ['from' => $from->toDateString(), 'until' => $until->toDateString()]);
                $account = fn (string $key): int => (int) LedgerAccount::system($key)->getKey();
                // On the period's last day; its month closed already, on the day it was filed.
                $date = $this->books->isClosed($company, $until->format('Y-m')) ? $filedOn : $until;
                $this->books->assertOpen($company, $date);

                $return->journal_voucher_id = $this->vouchers->record($return, JournalVoucherKind::VAT_RETURN, $company, $date, $name, $reference, [
                    ['account' => $account('vat_payable'), 'amount' => round($output - $inputBefore, 2)],
                    ['account' => $account('vat_recoverable'), 'amount' => -round($input - $inputBefore, 2)],
                    ['account' => $account('vat_due'), 'amount' => -round($output - $input, 2)],
                ], $by)->getKey();
                $return->save();
            }

            return $return;
        });
    }

    /**
     * What is still to be paid of a return: less its payments, those waiting for approval too — and never more than
     * the books owe the tax authority, for one entered straight on the account.
     */
    public function owed(VatReturn $return): float
    {
        $due = (int) LedgerAccount::system('vat_due')->getKey();
        $payments = $return->payments()->with('lines')->get();
        $paid = fn (Collection $entries): float => (float) $entries->flatMap(fn (MoneyEntry $entry) => $entry->lines)->where('ledger_account_id', $due)->sum('net');
        $inBooks = (float) JournalLine::query()->where('ledger_account_id', $due)
            ->whereHas('voucher', fn (Builder $query) => $query->posted()->where('company_id', $return->company_id))
            ->sum(DB::raw('credit - debit'));

        return max(0.0, round(min((float) $return->payable - $paid($payments), $inBooks - $paid($payments->reject(fn (MoneyEntry $entry): bool => $entry->isPosted()))), 2));
    }

    /** The returns of a company with something still to pay, the latest first. @return Collection<int, VatReturn> */
    public function unpaid(int $companyId): Collection
    {
        return VatReturn::query()->where('company_id', $companyId)->where('payable', '>', 0)->orderByDesc('ends_on')->get()
            ->filter(fn (VatReturn $return): bool => $this->owed($return) > 0)->values();
    }

    /**
     * A return paid from a bank account, sent for approval. What was paid above what is due is the bank's charges; below
     * it, the rest is still due.
     */
    public function pay(VatReturn $return, LedgerAccount $account, float $paid, CarbonInterface $date, ?string $reference, User $by): MoneyEntry
    {
        return DB::transaction(function () use ($return, $account, $paid, $date, $reference, $by): MoneyEntry {
            $this->books->lock((int) $return->company_id);
            $owed = $this->owed($return);

            if ($owed <= 0) {
                throw new RuntimeException(__('Nothing is left to pay on this return.'));
            }
            if ($paid <= 0) {
                throw new RuntimeException(__('Enter the amount.'));
            }
            if ($account->currency !== null) {
                throw new RuntimeException(__('The VAT is paid in dirhams: choose a dirham account.'));
            }

            $name = __('VAT return :from – :until', ['from' => $return->starts_on->toDateString(), 'until' => $return->ends_on->toDateString()]);
            $entry = new MoneyEntry([
                'company_id' => $return->company_id,
                'kind' => MoneyEntryKind::PAYMENT,
                'ledger_account_id' => $account->getKey(),
                'method' => MoneyMethod::TRANSFER,
                'date' => $date->toDateString(),
                'reference' => $reference,
                'description' => $name,
                'vat_return_id' => $return->getKey(),
            ]);
            $entry->created_by = $by->getKey();
            $entry->save();
            $entry->lines()->create(['ledger_account_id' => LedgerAccount::system('vat_due')->getKey(), 'description' => $name, 'net' => min($paid, $owed)]);

            if (($charges = self::charges($paid, $owed)) > 0) {
                $entry->lines()->create(['ledger_account_id' => LedgerAccount::system('bank_charges')->getKey(), 'description' => __('Bank charges').' — '.$name, 'net' => $charges, 'position' => 1]);
            }

            return $this->money->submit($this->money->total($entry));
        });
    }

    /** What of a payment is above what is due. */
    public static function charges(float $paid, float $owed): float
    {
        return max(0.0, round($paid - $owed, 2));
    }

    /** The last return filed, taken back: its entries are free again, its voucher reversed. */
    public function withdraw(VatReturn $return, User $by, string $reason): void
    {
        DB::transaction(function () use ($return, $by, $reason): void {
            $company = $this->books->lock((int) $return->company_id);

            if (VatReturn::query()->where('company_id', $company->getKey())->where('ends_on', '>', $return->ends_on->copy()->addDay()->toDateString())->exists()) {
                throw new RuntimeException(__('Take back the later returns first.'));
            }
            if ($return->payments()->exists()) {
                throw new RuntimeException(__('It is paid, or its payment is prepared. Cancel or delete the payment first.'));
            }
            if ($return->voucher !== null) {
                $date = $this->books->isClosed($company, $return->voucher->date->format('Y-m')) ? now() : $return->voucher->date;
                $this->vouchers->reverse($return->voucher, $by, $date, $reason, bySource: true);
            }

            VatEntry::query()->where('vat_return_id', $return->getKey())->update(['vat_return_id' => null]);
            $return->delete();
        });
    }
}
