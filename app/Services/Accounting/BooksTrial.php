<?php

namespace App\Services\Accounting;

use App\Enums\BookEntryStatus;
use App\Enums\JournalVoucherKind;
use App\Models\Company;
use App\Support\Dates;
use Carbon\CarbonInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * A test period before a company's books start: everything can be entered and posted, dated in it, until the day they
 * start. Then it is cleared — only what is dated in it; the opening balances, and what is dated since the books
 * started, stay. Until then no month is closed and no VAT return is filed: its figures are in the balances.
 */
class BooksTrial
{
    public function __construct(private readonly Books $books) {}

    public function open(Company $company, CarbonInterface $from): void
    {
        DB::transaction(function () use ($company, $from): void {
            $fresh = $this->books->lock((int) $company->getKey());
            $start = $fresh->books_start_on ?? throw new RuntimeException(__('The books of this company are not open yet.'));

            if ($fresh->books_trial_from !== null) {
                throw new RuntimeException(__('A test period is open already.'));
            }
            if (now()->toDateString() >= $start->toDateString()) {
                throw new RuntimeException(__('The books started on :date: there is no test period any more.', ['date' => Dates::date($start)]));
            }
            if ($from->toDateString() > now()->toDateString()) {
                throw new RuntimeException(__('The test period starts today, or on a day before.'));
            }

            $company->update(['books_trial_from' => $from->toDateString()]);
        });
    }

    /** How many entries clearing it deletes: vouchers, invoices, bills, receipts, payments and bank statements. */
    public function count(Company $company): int
    {
        $of = $this->entries($company);

        return count($of['documents']) + count($of['money']) + count($of['vouchers']) + count($of['statements']);
    }

    /** Its entries deleted and the period closed, or neither. */
    public function clear(Company $company): void
    {
        DB::transaction(function () use ($company): void {
            $fresh = $this->books->lock((int) $company->getKey());

            if ($fresh->books_trial_from === null) {
                throw new RuntimeException(__('No test period is open.'));
            }

            $of = $this->entries($fresh);
            $lines = fn (): Builder => DB::table('journal_lines')->whereIn('journal_voucher_id', $of['vouchers'])->select('id');
            $assets = DB::table('fixed_assets')->whereIn('journal_line_id', $lines())->pluck('id')->all();
            $this->assertNothingRestsOn($of, $lines, $assets);

            DB::table('bank_statements')->whereIn('id', $of['statements'])->delete();
            DB::table('fixed_assets')->whereIn('id', $assets)->delete();
            DB::table('fixed_assets')->whereIn('disposal_voucher_id', $of['vouchers'])->update(['disposed_on' => null, 'disposal_reason' => null, 'disposal_voucher_id' => null]);
            DB::table('depreciation_runs')->whereIn('journal_voucher_id', $of['vouchers'])->delete();
            DB::table('vat_entries')->whereIn('journal_voucher_id', $of['vouchers'])->delete();
            DB::table('money_entries')->whereIn('id', $of['money'])->delete();
            DB::table('trade_documents')->whereIn('id', $of['documents'])->update(['credits_id' => null]);
            DB::table('trade_documents')->whereIn('id', $of['documents'])->delete();
            DB::table('journal_vouchers')->whereIn('id', $of['vouchers'])->update(['reverses_id' => null]);
            DB::table('journal_vouchers')->whereIn('id', $of['vouchers'])->delete();

            $company->update(['books_trial_from' => null]);
        });
    }

    /**
     * What is dated before the books start and is not their opening. With it, whatever was cancelled since on an invoice
     * of it, and every reversal of its vouchers: they come to nothing only together.
     *
     * @return array{documents: list<int>, money: list<int>, vouchers: list<int>, statements: list<int>}
     */
    private function entries(Company $company): array
    {
        $start = $company->books_start_on->toDateString();
        $of = fn (string $table): Builder => DB::table($table)->where('company_id', $company->getKey());
        $cancelled = BookEntryStatus::CANCELLED->value;

        $documents = $of('trade_documents')->where('is_opening', false)->where('date', '<', $start)->pluck('id');
        $documents = $documents->concat($of('trade_documents')->whereIn('credits_id', $documents)->where('status', $cancelled)->pluck('id'))->unique();
        $money = $of('money_entries')->where(fn (Builder $query) => $query
            ->where('date', '<', $start)
            ->orWhere(fn (Builder $query) => $query->where('status', $cancelled)
                ->whereIn('id', DB::table('money_lines')->whereIn('trade_document_id', $documents)->select('money_entry_id'))))->pluck('id');

        $opening = $of('journal_vouchers')->where('kind', JournalVoucherKind::OPENING->value)->pluck('id');
        $vouchers = $of('journal_vouchers')->where('date', '<', $start)->whereNotIn('id', $opening)
            ->where(fn (Builder $query) => $query->whereNull('reverses_id')->orWhereNotIn('reverses_id', $opening))->pluck('id')
            ->concat(DB::table('trade_documents')->whereIn('id', $documents)->whereNotNull('journal_voucher_id')->pluck('journal_voucher_id'))
            ->concat(DB::table('money_entries')->whereIn('id', $money)->whereNotNull('journal_voucher_id')->pluck('journal_voucher_id'));
        $vouchers = $vouchers->concat($of('journal_vouchers')->whereIn('reverses_id', $vouchers)->pluck('id'))->unique();

        return [
            'documents' => $documents->values()->all(),
            'money' => $money->values()->all(),
            'vouchers' => $vouchers->values()->all(),
            'statements' => $of('bank_statements')->where('starts_on', '<', $start)->pluck('id')->all(),
        ];
    }

    /** Something entered since the books started, on something of the test, is somebody's to decide on. */
    private function assertNothingRestsOn(array $of, callable $lines, array $assets): void
    {
        $rests = [
            __('a receipt or a payment on an invoice or a bill of the test') => DB::table('money_lines')->whereIn('trade_document_id', $of['documents'])->whereNotIn('money_entry_id', $of['money'])->exists(),
            __('a credit note on an invoice or a bill of the test') => DB::table('trade_documents')->whereIn('credits_id', $of['documents'])->whereNotIn('id', $of['documents'])->exists(),
            __('a bank statement matched with an entry of the test') => DB::table('bank_match_entries')
                ->join('bank_matches', 'bank_matches.id', '=', 'bank_match_entries.bank_match_id')
                ->whereIn('bank_match_entries.journal_line_id', $lines())->whereNotIn('bank_matches.bank_statement_id', $of['statements'])->exists(),
            __('the depreciation of an asset bought in the test') => DB::table('fixed_asset_depreciations')
                ->join('depreciation_runs', 'depreciation_runs.id', '=', 'fixed_asset_depreciations.depreciation_run_id')
                ->whereIn('fixed_asset_depreciations.fixed_asset_id', $assets)
                ->where(fn (Builder $query) => $query->whereNull('depreciation_runs.journal_voucher_id')->orWhereNotIn('depreciation_runs.journal_voucher_id', $of['vouchers']))->exists(),
        ];

        if ($rests = array_keys(array_filter($rests))) {
            throw new RuntimeException(__('Entered since the books started: :what. Cancel or take it back first.', ['what' => implode(', ', $rests)]));
        }
    }
}
