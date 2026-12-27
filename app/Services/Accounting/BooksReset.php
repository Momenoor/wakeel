<?php

namespace App\Services\Accounting;

use Database\Seeders\AccountingBooksSeeder;
use Illuminate\Support\Facades\DB;

/**
 * Every company's books emptied, to start them again: only the chart of accounts stays, with the settings (the
 * companies' own, the designs). Matters, their fees and collections, payroll and the parties are not the books': they
 * stay too. All of it goes, or nothing.
 */
class BooksReset
{
    /** In the order they can go: each before what it refers to. */
    public const TABLES = [
        'bank_match_entries', 'bank_statement_lines', 'bank_matches', 'bank_statements',
        'fixed_asset_depreciations', 'depreciation_runs', 'fixed_assets',
        'vat_entries', 'vat_returns',
        'money_lines', 'money_entries',
        'trade_document_lines', 'trade_documents',
        'journal_lines', 'journal_vouchers',
        'book_months', 'exchange_rates',
    ];

    /** @return array<string, int> how many rows each table has */
    public function rows(): array
    {
        return collect(self::TABLES)->mapWithKeys(fn (string $table): array => [$table => DB::table($table)->count()])->all();
    }

    /** @param  (callable(): mixed)|null  $then  done with it, or neither */
    public function run(?callable $then = null): void
    {
        DB::transaction(function () use ($then): void {
            // The two that refer to rows of their own table.
            DB::table('trade_documents')->update(['credits_id' => null]);
            DB::table('journal_vouchers')->update(['reverses_id' => null]);

            foreach (self::TABLES as $table) {
                DB::table($table)->delete();
            }

            // Not started: the opening balances may be of another day this time.
            DB::table('companies')->update(['books_start_on' => null, 'books_trial_from' => null]);

            if ($then !== null) {
                $then();
            }
        });
    }

    /** The books filled from the QuickBooks exports in their folder. */
    public function fill(): void
    {
        app(AccountingBooksSeeder::class)->setContainer(app())->__invoke();
    }
}
