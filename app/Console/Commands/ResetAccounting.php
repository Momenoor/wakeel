<?php

namespace App\Console\Commands;

use App\Services\Backup\DatabaseBackup;
use Database\Seeders\AccountingBooksSeeder;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Every company's books emptied, to start them again: only the chart of accounts stays, with the settings (the
 * companies' own, the designs). Matters, their fees and collections, payroll and the parties are not the books': they
 * stay too. The database is backed up first; all of it goes, or nothing.
 */
#[Signature('accounting:reset {--seed : Fill the books again from the QuickBooks exports (AccountingBooksSeeder)} {--no-backup : Do not back the database up first} {--force : Do not ask}')]
#[Description('Empty the accounting books, keeping the chart of accounts')]
class ResetAccounting extends Command
{
    /** In the order they can go: each before what it refers to. */
    private const TABLES = [
        'bank_match_entries', 'bank_statement_lines', 'bank_matches', 'bank_statements',
        'fixed_asset_depreciations', 'depreciation_runs', 'fixed_assets',
        'vat_entries', 'vat_returns',
        'money_lines', 'money_entries',
        'trade_document_lines', 'trade_documents',
        'journal_lines', 'journal_vouchers',
        'book_months', 'exchange_rates',
    ];

    public function handle(DatabaseBackup $backup): int
    {
        $rows = collect(self::TABLES)->mapWithKeys(fn (string $table): array => [$table => DB::table($table)->count()]);

        $this->table(['Table', 'Rows to delete'], $rows->map(fn (int $count, string $table): array => [$table, $count])->values()->all());
        $this->line('Kept: the chart of accounts, matters with their fees and collections, payroll, customers and suppliers, settings.');

        if (! $this->option('force') && ! $this->confirm('Delete all of this, for every company?')) {
            $this->info('Nothing was deleted.');

            return self::FAILURE;
        }

        if (! $this->option('no-backup') && ! $this->backUp($backup)) {
            return self::FAILURE;
        }

        try {
            DB::transaction(function (): void {
                // The two that refer to rows of their own table.
                DB::table('trade_documents')->update(['credits_id' => null]);
                DB::table('journal_vouchers')->update(['reverses_id' => null]);

                foreach (self::TABLES as $table) {
                    DB::table($table)->delete();
                }

                // Not started: the opening balances may be of another day this time.
                DB::table('companies')->update(['books_start_on' => null]);

                if ($this->option('seed')) {
                    $this->call('db:seed', ['--class' => AccountingBooksSeeder::class, '--force' => true]);
                }
            });
        } catch (Throwable $e) {
            $this->error('Nothing was deleted: '.$e->getMessage());

            return self::FAILURE;
        }

        $this->info("The books are empty: {$rows->sum()} rows deleted, the chart of accounts kept.".($this->option('seed') ? ' Filled again from the QuickBooks exports.' : ''));

        return self::SUCCESS;
    }

    private function backUp(DatabaseBackup $backup): bool
    {
        if ($backup->running()) {
            $this->error('A backup is being made already. Try again when it has finished.');

            return false;
        }

        $this->line('Backing the database up …');
        $backup->start();

        do {
            $state = $backup->step();
        } while ($state !== null && ! $state['done']);

        if ($state === null || $state['error'] !== null) {
            $this->error('Nothing was deleted: the backup failed. '.($state['error'] ?? 'Another one is being made.'));

            return false;
        }

        $this->info("Backup: storage/app/private/backups/{$state['name']}");

        return true;
    }
}
