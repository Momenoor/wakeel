<?php

namespace App\Services\Accounting;

use App\Enums\CashFlowClass;
use App\Enums\JournalVoucherKind;
use App\Enums\LedgerAccountType;
use App\Models\Company;
use App\Models\FixedAsset;
use App\Models\JournalVoucher;
use App\Models\LedgerAccount;
use App\Models\Matter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The four statements, read from the posted vouchers of one company, each beside the period it is compared with. Added
 * up in fils, so a total is what its rows add up to. The opening balances are what the books started with, not
 * something that happened in a period: a period reaching behind their start begins with them.
 *
 * A row: label, level, the amounts of the periods (null for one before the books), and whether it is a heading or a total.
 *
 * @phpstan-type Period array{0: string, 1: string}
 * @phpstan-type Row array{label: string, level: int, amounts: list<float|null>, heading: bool, total: bool, account_id: int|null}
 */
class FinancialStatements
{
    /** @var Collection<int, LedgerAccount>|null */
    private ?Collection $accounts = null;

    /**
     * @param  list<Period>  $periods
     * @return list<Row>
     */
    public function income(Company $company, array $periods): array
    {
        $moved = $this->each($company, $periods, fn (string $from, string $until): array => $this->movements($company, $from, $until));

        return [
            ...$this->tree(LedgerAccountType::INCOME, $moved, -1),
            ...$this->tree(LedgerAccountType::EXPENSE, $moved, 1),
            $this->total(__('Profit (loss) of the period'), $this->map($moved, $this->profit(...))),
        ];
    }

    /**
     * On the last day of each period.
     *
     * @param  list<Period>  $periods
     * @return list<Row>
     */
    public function position(Company $company, array $periods): array
    {
        $closing = array_map(function (array $period) use ($company): ?array {
            // The day before the books start has the opening balances.
            return $company->books_start_on === null || $period[1] < ($company->books_trial_from ?? $company->books_start_on->copy()->subDay())->toDateString() ? null : $this->closing($company, $period[1]);
        }, $periods);
        $profit = $this->map($closing, $this->profit(...));
        $sum = fn (LedgerAccountType ...$types): array => $this->map($closing, fn (array $balances): int => $this->sumOf($balances, $types));
        $equity = $this->map($closing, fn (array $balances): int => -$this->sumOf($balances, [LedgerAccountType::EQUITY]) + $this->profit($balances));
        $both = $this->map($closing, fn (array $balances): int => -$this->sumOf($balances, [LedgerAccountType::LIABILITY, LedgerAccountType::EQUITY]) + $this->profit($balances));

        return [
            ...$this->tree(LedgerAccountType::ASSET, $closing, 1),
            $this->total(__('Total assets'), $sum(LedgerAccountType::ASSET)),
            ...$this->tree(LedgerAccountType::LIABILITY, $closing, -1),
            ...$this->tree(LedgerAccountType::EQUITY, $closing, -1, totals: false),
            $this->row(__('Profit (loss) of the year so far'), 1, $profit),
            $this->total(__('Total equity'), $equity, 0),
            $this->total(__('Total liabilities and equity'), $both),
        ];
    }

    /**
     * Where the money came from and went, from the profit back to the cash (the indirect method).
     *
     * @param  list<Period>  $periods
     * @return list<Row>
     */
    public function cashFlow(Company $company, array $periods): array
    {
        $flows = $this->each($company, $periods, fn (string $from, string $until): array => $this->flows($company, $from, $until));
        $of = fn (string $key): array => $this->map($flows, fn (array $flow): int => $flow[$key]);
        $rows = [$this->heading(CashFlowClass::OPERATING->getLabel()), $this->row(__('Profit (loss) of the period'), 1, $of('profit'))];

        foreach (['depreciation' => __('Depreciation, which takes no money'), 'disposal' => __('Loss (gain) on assets sold'), 'exchange' => __('Exchange differences on the money held')] as $key => $label) {
            $rows[] = $this->row($label, 1, $of($key));
        }

        foreach (CashFlowClass::cases() as $class) {
            if ($class !== CashFlowClass::OPERATING) {
                $rows[] = $this->heading($class->getLabel());
            }
            if ($class === CashFlowClass::INVESTING) {
                $rows[] = $this->row(__('Received for assets sold'), 1, $of('proceeds'));
            }
            foreach ($this->accounts() as $id => $account) {
                $rows[] = $this->row($account->displayName(), 1, $this->map($flows, fn (array $flow): int => $flow[$class->value][$id] ?? 0), $id);
            }
            $rows[] = $this->total(match ($class) {
                CashFlowClass::OPERATING => __('Net cash from operating activities'),
                CashFlowClass::INVESTING => __('Net cash from investing activities'),
                CashFlowClass::FINANCING => __('Net cash from financing activities'),
            }, $this->map($flows, fn (array $flow): int => $flow['total_'.$class->value]), 0);
        }

        $rows[] = $this->row(__('Exchange differences on the money held'), 0, $this->map($flows, fn (array $flow): int => -$flow['exchange']));
        $rows[] = $this->total(__('Increase (decrease) in cash'), $of('change'));
        $rows[] = $this->row(__('Cash at the start'), 0, $of('start'), always: true);
        $rows[] = $this->total(__('Cash at the end'), $of('end'));

        return $this->withoutEmpty($rows);
    }

    /**
     * What each part of the equity began with, what changed it, and what it ended with — of one period.
     *
     * @param  Period  $period
     * @return list<array{label: string, opening: float, profit: float, moved: float, closing: float, total: bool}>
     */
    public function equity(Company $company, array $period): array
    {
        [$from, $until] = $this->within($company, $period) ?? [null, null];

        if ($from === null) {
            return [];
        }

        $before = $this->sums($this->posted($company, null, Carbon::parse($from)->subDay()->toDateString()));
        $moved = $this->movements($company, $from, $until);
        $retained = (int) LedgerAccount::system(LedgerAccount::RETAINED_EARNINGS)->getKey();
        $rows = [];
        $totals = [0, 0, 0];

        foreach ($this->accounts()->where('type', LedgerAccountType::EQUITY) as $id => $account) {
            // Profits, of the years before and of this one, are the retained earnings'.
            $row = [
                -($before[$id] ?? 0) + ($id === $retained ? $this->profit($before) : 0),
                $id === $retained ? $this->profit($moved) : 0,
                -($moved[$id] ?? 0),
            ];
            if ($row !== [0, 0, 0]) {
                $rows[] = $this->equityRow($id === $retained ? __('Retained earnings, with the profit of the period') : $account->displayName(), $row);
                $totals = array_map(fn (int $a, int $b): int => $a + $b, $totals, $row);
            }
        }

        return $rows === [] ? [] : [...$rows, [...$this->equityRow(__('Total equity'), $totals), 'total' => true]];
    }

    /**
     * What each matter brought in and cost in a period.
     *
     * @return Builder<Matter>
     */
    public function matters(int $companyId, string $from, string $until): Builder
    {
        $company = Company::query()->find($companyId) ?? new Company;
        $sums = $this->profitLines($company, $from, $until)->whereNotNull('journal_lines.matter_id')
            ->groupBy('journal_lines.matter_id')->addSelect('journal_lines.matter_id');

        return Matter::withTrashed()->joinSub($sums, 'sums', 'sums.matter_id', '=', 'matters.id')
            ->select('matters.*')
            ->selectRaw('ROUND(sums.income, 2) as income, ROUND(sums.costs, 2) as costs, ROUND(sums.income - sums.costs, 2) as profit');
    }

    /** What is of no matter: salaries, the office. @return array{income: float, costs: float} */
    public function ofNoMatter(int $companyId, string $from, string $until): array
    {
        $sums = $this->profitLines(Company::query()->find($companyId) ?? new Company, $from, $until)->whereNull('journal_lines.matter_id')->first();

        return ['income' => round((float) $sums?->income, 2), 'costs' => round((float) $sums?->costs, 2)];
    }

    private function profitLines(Company $company, string $from, string $until): QueryBuilder
    {
        return $this->posted($company, $from, $until)
            ->join('ledger_accounts', 'ledger_accounts.id', '=', 'journal_lines.ledger_account_id')
            ->whereIn('ledger_accounts.type', [LedgerAccountType::INCOME->value, LedgerAccountType::EXPENSE->value])
            ->selectRaw('SUM(CASE WHEN ledger_accounts.type = ? THEN journal_lines.credit - journal_lines.debit ELSE 0 END) as income', [LedgerAccountType::INCOME->value])
            ->selectRaw('SUM(CASE WHEN ledger_accounts.type = ? THEN journal_lines.debit - journal_lines.credit ELSE 0 END) as costs', [LedgerAccountType::EXPENSE->value]);
    }

    /** @return array<string, mixed> in fils, above zero for money coming in */
    private function flows(Company $company, string $from, string $until): array
    {
        $moved = $this->movements($company, $from, $until);
        $disposal = (int) LedgerAccount::system('asset_disposal')->getKey();
        // What left the assets' accounts with an asset sold or thrown away.
        $removed = $this->sums($this->posted($company, $from, $until)
            ->whereIn('journal_lines.journal_voucher_id', DB::table('journal_lines')->where('ledger_account_id', $disposal)->select('journal_voucher_id')));
        // The dirhams a rate alone added to or took off the money held.
        $exchange = $this->sums($this->posted($company, $from, $until)->whereNotNull('journal_lines.currency')->where('journal_lines.currency_amount', 0));
        $accumulated = [LedgerAccount::system('accumulated_depreciation')->getKey(), ...FixedAsset::query()->whereNotNull('accumulated_account_id')->distinct()->pluck('accumulated_account_id')];

        $flow = ['profit' => $this->profit($moved), 'depreciation' => 0, 'proceeds' => 0, 'exchange' => 0, 'change' => 0];
        $flow += array_fill_keys(array_column(CashFlowClass::cases(), 'value'), []);
        $bookValue = 0;

        foreach ($this->accounts() as $id => $account) {
            $amount = -($moved[$id] ?? 0);

            if ($account->holds_money) {
                $flow['change'] -= $amount;
                $flow['exchange'] -= $exchange[$id] ?? 0;
            } elseif (in_array($account->type, [LedgerAccountType::INCOME, LedgerAccountType::EXPENSE], true)) {
                continue;
            } else {
                $class = $this->classOf($account);

                if ($class === CashFlowClass::INVESTING) {
                    $bookValue -= $removed[$id] ?? 0;
                    $amount += $removed[$id] ?? 0;
                }
                if (in_array($id, $accumulated, true)) {
                    $flow['depreciation'] += $amount;
                } else {
                    $flow[$class->value][$id] = $amount;
                }
            }
        }

        // The account has what they were sold for less what they still counted for: the first is of investing.
        $result = -($moved[$disposal] ?? 0);
        $flow['disposal'] = -$result;
        $flow['proceeds'] = $result + $bookValue;
        $flow['total_operating'] = $flow['profit'] + $flow['depreciation'] + $flow['disposal'] + $flow['exchange'] + array_sum($flow['operating']);
        $flow['total_investing'] = $flow['proceeds'] + array_sum($flow['investing']);
        $flow['total_financing'] = array_sum($flow['financing']);
        $before = $this->sums($this->posted($company, null, Carbon::parse($from)->subDay()->toDateString()));
        $flow['start'] = (int) $this->accounts()->where('holds_money', true)->keys()->sum(fn (int $id): int => $before[$id] ?? 0);
        $flow['end'] = $flow['start'] + $flow['change'];

        return $flow;
    }

    /** As chosen on the account, or by its place: the fixed assets, the equity and the loans; the rest is the work itself. */
    private function classOf(LedgerAccount $account): CashFlowClass
    {
        return $account->cash_flow ?? match ($account->type) {
            LedgerAccountType::ASSET => $this->isUnder($account, 'accumulated_depreciation') ? CashFlowClass::INVESTING : CashFlowClass::OPERATING,
            LedgerAccountType::EQUITY => CashFlowClass::FINANCING,
            LedgerAccountType::LIABILITY => $account->system_key === null && $this->isUnder($account, 'eosg_provision') ? CashFlowClass::FINANCING : CashFlowClass::OPERATING,
            default => CashFlowClass::OPERATING,
        };
    }

    /** Whether it is under the heading one of Wakeel's accounts is under — a heading of the whole chart is none. */
    private function isUnder(LedgerAccount $account, string $key): bool
    {
        $heading = $this->accounts()->firstWhere('system_key', $key)?->parent_id;

        if ($account->system_key === $key) {
            return true;
        }
        if ($heading === null || $this->accounts()->get($heading)?->parent_id === null) {
            return false;
        }
        for ($up = $account->parent_id; $up !== null; $up = $this->accounts()->get($up)?->parent_id) {
            if ((int) $up === (int) $heading) {
                return true;
            }
        }

        return false;
    }

    /**
     * The accounts of a type under their headings, those with nothing in any period left out.
     *
     * @param  list<array<int, int>|null>  $periods
     * @return list<Row>
     */
    private function tree(LedgerAccountType $type, array $periods, int $side, bool $totals = true): array
    {
        $accounts = $this->accounts()->where('type', $type);
        $children = $accounts->groupBy(fn (LedgerAccount $account): int => (int) $account->parent_id, preserveKeys: true);

        $walk = function (LedgerAccount $account, int $level) use (&$walk, $children, $periods, $side, $totals): array {
            $own = $this->map($periods, fn (array $balances): int => ($balances[$account->getKey()] ?? 0) * $side);

            if (! $account->is_group) {
                return [array_filter($own) === [] ? [] : [$this->row($account->displayName(), $level, $own, (int) $account->getKey())], $own];
            }

            $rows = [];
            $sum = $own;

            foreach ($children->get($account->getKey(), []) as $child) {
                [$under, $amounts] = $walk($child, $level + 1);
                $rows = [...$rows, ...$under];
                $sum = array_map(fn (?int $a, ?int $b): ?int => $a === null ? null : $a + $b, $sum, $amounts);
            }

            if ($rows !== []) {
                $rows = [$this->heading($account->displayName(), $level), ...$rows];
                // The assets' own total has the statement's words for it.
                if ($level > 0 || ($totals && $account->type !== LedgerAccountType::ASSET)) {
                    $rows[] = $this->total(__('Total :name', ['name' => $account->displayName()]), $sum, $level);
                }
            }

            return [$rows, $sum];
        };

        return $accounts->whereNull('parent_id')->flatMap(fn (LedgerAccount $root): array => $walk($root, 0)[0])->values()->all();
    }

    /**
     * @param  list<Period>  $periods
     * @return list<array<string|int, mixed>|null>
     */
    private function each(Company $company, array $periods, callable $of): array
    {
        return array_map(function (array $period) use ($company, $of): ?array {
            $within = $this->within($company, $period);

            return $within === null ? null : $of(...$within);
        }, $periods);
    }

    /** The part of a period since the books started; null for one before them. @param Period $period @return Period|null */
    private function within(Company $company, array $period): ?array
    {
        $start = ($company->books_trial_from ?? $company->books_start_on)?->toDateString();

        return $start === null || $period[1] < $start ? null : [max($period[0], $start), $period[1]];
    }

    /** @return array<int, int> fils by account, a debit above zero */
    private function movements(Company $company, string $from, string $until): array
    {
        return $this->sums($this->posted($company, $from, $until));
    }

    /** What each account has at the end of a day: income and expenses of its year, those of the years before in retained earnings. @return array<int, int> */
    private function closing(Company $company, string $day): array
    {
        $year = Carbon::parse($day)->startOfYear();
        $balances = $this->sums($this->posted($company, null, $day));
        $before = $this->sums($this->posted($company, null, $year->copy()->subDay()->toDateString()));
        $retained = (int) LedgerAccount::system(LedgerAccount::RETAINED_EARNINGS)->getKey();
        $balances[$retained] = ($balances[$retained] ?? 0) - $this->profit($before);

        foreach ($this->accounts()->whereIn('type', [LedgerAccountType::INCOME, LedgerAccountType::EXPENSE])->keys() as $id) {
            $balances[$id] = ($balances[$id] ?? 0) - ($before[$id] ?? 0);
        }

        return $balances;
    }

    /** @param array<int, int> $balances */
    private function profit(array $balances): int
    {
        return -$this->sumOf($balances, [LedgerAccountType::INCOME, LedgerAccountType::EXPENSE]);
    }

    /** @param array<int, int> $balances @param array<LedgerAccountType> $types */
    private function sumOf(array $balances, array $types): int
    {
        return (int) $this->accounts()->whereIn('type', $types)->keys()->sum(fn (int $id): int => $balances[$id] ?? 0);
    }

    /** @return array<int, int> */
    private function sums(QueryBuilder $lines): array
    {
        return $lines->groupBy('journal_lines.ledger_account_id')
            ->selectRaw('journal_lines.ledger_account_id as id, SUM(journal_lines.debit) - SUM(journal_lines.credit) as net')
            ->get()->mapWithKeys(fn (object $row): array => [(int) $row->id => JournalVoucher::fils($row->net)])->all();
    }

    private function posted(Company $company, ?string $from, string $until): QueryBuilder
    {
        return DB::table('journal_lines')
            ->join('journal_vouchers', 'journal_vouchers.id', '=', 'journal_lines.journal_voucher_id')
            ->tap(fn (QueryBuilder $query) => LedgerReports::constrain($query, (int) $company->getKey(), $from, $until))
            // The opening balances did not move: they are dated within a test period.
            ->when($from !== null, fn (QueryBuilder $query) => $query->where('journal_vouchers.kind', '!=', JournalVoucherKind::OPENING->value));
    }

    /** @return Collection<int, LedgerAccount> */
    private function accounts(): Collection
    {
        return $this->accounts ??= LedgerAccount::query()->orderBy('code')->get()->keyBy(fn (LedgerAccount $account): int => (int) $account->getKey());
    }

    /** @param list<array<string|int, mixed>|null> $periods @return list<int|null> */
    private function map(array $periods, callable $of): array
    {
        return array_map(fn (?array $period): ?int => $period === null ? null : $of($period), $periods);
    }

    /** @param list<int|null> $fils @return Row */
    private function row(string $label, int $level, array $fils, ?int $account = null, bool $always = false): array
    {
        return ['label' => $label, 'level' => $level, 'amounts' => array_map(fn (?int $amount): ?float => $amount === null ? null : $amount / 100, $fils), 'heading' => false, 'total' => false, 'account_id' => $account, 'always' => $always];
    }

    /** @param list<int|null> $fils @return Row */
    private function total(string $label, array $fils, int $level = 0): array
    {
        return [...$this->row($label, $level, $fils), 'total' => true];
    }

    /** @return Row */
    private function heading(string $label, int $level = 0): array
    {
        return [...$this->row($label, $level, []), 'heading' => true];
    }

    /** @param array{int, int, int} $fils @return array{label: string, opening: float, profit: float, moved: float, closing: float, total: bool} */
    private function equityRow(string $label, array $fils): array
    {
        return ['label' => $label, 'opening' => (float) ($fils[0] / 100), 'profit' => (float) ($fils[1] / 100), 'moved' => (float) ($fils[2] / 100), 'closing' => (float) (array_sum($fils) / 100), 'total' => false];
    }

    /** @param list<Row> $rows @return list<Row> */
    private function withoutEmpty(array $rows): array
    {
        return array_values(array_filter($rows, fn (array $row): bool => $row['heading'] || $row['total'] || $row['always'] || array_filter($row['amounts']) !== []));
    }
}
