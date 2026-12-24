<?php

namespace App\Services\Accounting;

use App\Enums\JournalVoucherKind;
use App\Enums\LedgerAccountType;
use App\Models\Company;
use App\Models\DepreciationRun;
use App\Models\FixedAsset;
use App\Models\JournalLine;
use App\Models\JournalVoucher;
use App\Models\LedgerAccount;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** The depreciation of what the office owns, a voucher a month, and an asset sold or thrown away leaving the books. */
class FixedAssets
{
    public function __construct(private readonly Books $books, private readonly JournalVouchers $vouchers) {}

    /**
     * What each asset is still to be depreciated until a month's end: what it should be by then, less what was
     * recorded. A month missed, or an asset entered late, is caught up.
     *
     * @return Collection<int, float> by asset
     */
    public function due(Company $company, Carbon $month): Collection
    {
        if ($company->books_start_on === null) {
            return collect();
        }

        return $this->owned($company)
            ->mapWithKeys(fn (FixedAsset $asset): array => [(int) $asset->getKey() => round($asset->scheduledUntil($month, $company->books_start_on) - (float) $asset->getAttribute('recorded'), 2)])
            ->reject(fn (float $amount): bool => $amount === 0.0);
    }

    /** @return Collection<int, FixedAsset> */
    private function owned(Company $company): Collection
    {
        return FixedAsset::query()->where('company_id', $company->getKey())->whereNull('disposed_on')
            ->withSum('depreciations as recorded', 'amount')->with('account')->orderBy('id')->get()->keyBy('id');
    }

    /** Whether a month is to be depreciated before it is closed. */
    public function isDue(Company $company, Carbon $month): bool
    {
        return ! DepreciationRun::query()->where('company_id', $company->getKey())->where('month', '>=', $month->format('Y-m'))->exists()
            && $this->due($company, $month)->isNotEmpty();
    }

    /** @param string $month YYYY-MM */
    public function depreciate(Company $company, string $month, User $by): DepreciationRun
    {
        return DB::transaction(function () use ($company, $month, $by): DepreciationRun {
            $company = $this->books->lock((int) $company->getKey());
            $end = Carbon::parse($month.'-01')->endOfMonth()->startOfDay();
            $last = DepreciationRun::query()->where('company_id', $company->getKey())->max('month');

            if ($last !== null && $month <= $last) {
                throw new RuntimeException(__('The depreciation of :month is in the books already.', ['month' => $last]));
            }
            if ($end->isFuture()) {
                throw new RuntimeException(__('The month :month has not ended yet.', ['month' => $month]));
            }

            $due = $this->due($company, $end);

            if ($due->isEmpty()) {
                throw new RuntimeException(__('Nothing is to be depreciated in :month.', ['month' => $month]));
            }

            $run = DepreciationRun::create(['company_id' => $company->getKey(), 'month' => $month, 'created_by' => $by->getKey()]);
            $lines = [];

            foreach ($this->owned($company)->only($due->keys()->all()) as $asset) {
                $run->depreciations()->create(['fixed_asset_id' => $asset->getKey(), 'amount' => $due[$asset->getKey()]]);

                // One line for the assets of a kind, not one for each chair.
                foreach ([[$asset->expenseAccountId(), 1], [$asset->accumulatedAccountId(), -1]] as [$account, $side]) {
                    $key = $account.'.'.$asset->ledger_account_id;
                    $lines[$key] ??= ['account' => $account, 'amount' => 0.0, 'description' => $asset->account->displayName()];
                    $lines[$key]['amount'] += $due[$asset->getKey()] * $side;
                }
            }

            $voucher = $this->vouchers->record($run, JournalVoucherKind::DEPRECIATION, $company, $end, __('Depreciation of :month', ['month' => $month]), $month, array_values($lines), $by);
            $run->forceFill(['journal_voucher_id' => $voucher->getKey()])->save();

            return $run;
        });
    }

    /** The last month's only: what comes after goes on from it. */
    public function takeBack(Company $company, User $by): string
    {
        return DB::transaction(function () use ($company, $by): string {
            $company = $this->books->lock((int) $company->getKey());
            $run = DepreciationRun::query()->where('company_id', $company->getKey())->orderByDesc('month')->first()
                ?? throw new RuntimeException(__('No depreciation is in the books.'));

            if (FixedAsset::query()->whereNotNull('disposed_on')->whereHas('depreciations', fn (Builder $query) => $query->where('depreciation_run_id', $run->getKey()))->exists()) {
                throw new RuntimeException(__('An asset of that month was disposed of since. Take that back first.'));
            }

            $this->vouchers->reverse($run->voucher, $by, $run->voucher->date, __('to be counted again'), bySource: true);
            $run->delete();

            return $run->month;
        });
    }

    /**
     * Sold, lost or thrown away: its cost and its depreciation leave the books, and what it still counted for is a
     * loss. What it was sold for is an invoice of its own, on the same account: together they are the gain or loss.
     */
    public function dispose(FixedAsset $asset, CarbonInterface $date, string $reason, User $by): FixedAsset
    {
        return DB::transaction(function () use ($asset, $date, $reason, $by): FixedAsset {
            $company = $this->books->lock((int) $asset->company_id);
            $asset = $this->owned($company)->get($asset->getKey()) ?? throw new RuntimeException(__('This asset is out of the books already.'));
            $before = Carbon::parse($date->toDateString())->startOfMonth()->subDay();

            if ($date->toDateString() < $asset->in_service_on->toDateString()) {
                throw new RuntimeException(__('It is not disposed of before it was used.'));
            }
            // Depreciated until the month before it left, and not in that month.
            if (($missing = $asset->scheduledUntil($before, $company->books_start_on) - (float) $asset->getAttribute('recorded')) && round($missing, 2) !== 0.0) {
                throw new RuntimeException(round($missing, 2) > 0
                    ? __('Record the depreciation until :month first.', ['month' => $before->format('Y-m')])
                    : __('It was depreciated after that day already. Take that depreciation back, or choose a later day.'));
            }

            $accumulated = $asset->accumulated();
            $about = ['party' => $asset->party_id, 'description' => $asset->number().' '.$asset->name];
            $voucher = $this->vouchers->record($asset, JournalVoucherKind::DISPOSAL, $company, $date, __(':asset out of the books: :reason', ['asset' => $about['description'], 'reason' => $reason]), $asset->number(), [
                [...$about, 'account' => $asset->accumulatedAccountId(), 'amount' => $accumulated],
                [...$about, 'account' => (int) LedgerAccount::system('asset_disposal')->getKey(), 'amount' => round((float) $asset->cost - $accumulated, 2)],
                [...$about, 'account' => (int) $asset->ledger_account_id, 'amount' => -(float) $asset->cost],
            ], $by);

            $asset->forceFill(['disposed_on' => $date->toDateString(), 'disposal_reason' => $reason, 'disposal_voucher_id' => $voucher->getKey()])->save();

            return $asset;
        });
    }

    public function takeDisposalBack(FixedAsset $asset, User $by, CarbonInterface $date): FixedAsset
    {
        return DB::transaction(function () use ($asset, $by, $date): FixedAsset {
            $this->books->lock((int) $asset->company_id);
            $asset = FixedAsset::query()->findOrFail($asset->getKey());

            if ($asset->disposed_on === null) {
                throw new RuntimeException(__('This asset is in the books.'));
            }

            $this->vouchers->reverse($asset->disposalVoucher, $by, $date, __('It is still owned'), bySource: true);
            $asset->forceFill(['disposed_on' => null, 'disposal_reason' => null, 'disposal_voucher_id' => null])->save();

            return $asset;
        });
    }

    /** The accounts an asset can be on. @return Builder<LedgerAccount> */
    public static function accounts(): Builder
    {
        return LedgerAccount::query()->postable()->where('type', LedgerAccountType::ASSET->value)->where('holds_money', false)->whereNull('system_key');
    }

    /** What was bought on the assets' accounts and is on no asset of the register. @return Builder<JournalLine> */
    public function purchasesNotRegistered(int $companyId): Builder
    {
        return JournalLine::query()->with(['voucher', 'account'])
            ->where('debit', '>', 0)
            ->whereIn('ledger_account_id', $this->accountsInUse()->select('id'))
            ->whereNotIn('id', FixedAsset::query()->whereNotNull('journal_line_id')->select('journal_line_id'))
            ->whereHas('voucher', fn (Builder $query) => $query->posted()->where('company_id', $companyId)
                ->whereNotIn('kind', [JournalVoucherKind::OPENING->value, JournalVoucherKind::REVERSAL->value])
                ->whereDoesntHave('reversal'));
    }

    /** Those under the same heading as the accumulated depreciation, and any the register uses. @return Builder<LedgerAccount> */
    private function accountsInUse(): Builder
    {
        $heading = LedgerAccount::query()->find(LedgerAccount::system('accumulated_depreciation')->parent_id);

        return LedgerAccount::query()->whereNull('system_key')->where('is_group', false)->where('holds_money', false)
            // A heading of the whole chart is no kind of asset.
            ->where(fn (Builder $query) => $query
                ->whereIn('id', $heading?->parent_id === null ? [] : $heading->withDescendantIds())
                ->orWhereIn('id', FixedAsset::query()->select('ledger_account_id')));
    }

    /**
     * The register against the ledger, account by account.
     *
     * @return Collection<int, array{account: string, register: float, ledger: float, difference: float}>
     */
    public function comparison(Company $company, string $until): Collection
    {
        $assets = $this->owned($company);
        $cost = $assets->groupBy('ledger_account_id')->map(fn (Collection $of): float => (float) $of->sum('cost'));
        $depreciated = $assets->groupBy(fn (FixedAsset $asset): int => $asset->accumulatedAccountId())->map(fn (Collection $of): float => -(float) $of->sum(fn (FixedAsset $asset): float => $asset->accumulated()));
        $accounts = LedgerAccount::query()->whereIn('id', [...$cost->keys(), ...$depreciated->keys(), LedgerAccount::system('accumulated_depreciation')->getKey(), ...$this->accountsInUse()->pluck('id')])->orderBy('code')->get();

        return $accounts->map(function (LedgerAccount $account) use ($cost, $depreciated, $company, $until): array {
            $register = round((float) ($cost[$account->getKey()] ?? 0) + (float) ($depreciated[$account->getKey()] ?? 0), 2);
            $ledger = app(LedgerReports::class)->currencyBalance((int) $company->getKey(), $account, $until);

            return ['account' => $account->label(), 'register' => $register, 'ledger' => $ledger, 'difference' => round($register - $ledger, 2)];
        })->reject(fn (array $row): bool => JournalVoucher::fils($row['register']) === 0 && JournalVoucher::fils($row['ledger']) === 0)->values();
    }
}
