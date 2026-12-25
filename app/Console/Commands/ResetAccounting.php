<?php

namespace App\Console\Commands;

use App\Services\Accounting\BooksReset;
use App\Services\Backup\DatabaseBackup;
use Database\Seeders\AccountingBooksSeeder;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Throwable;

/** Every company's books emptied, only the chart of accounts kept (BooksReset). The database is backed up first. */
#[Signature('accounting:reset {--seed : Fill the books again from the QuickBooks exports (AccountingBooksSeeder)} {--no-backup : Do not back the database up first} {--force : Do not ask}')]
#[Description('Empty the accounting books, keeping the chart of accounts')]
class ResetAccounting extends Command
{
    public function handle(DatabaseBackup $backup, BooksReset $reset): int
    {
        $rows = collect($reset->rows());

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
            $reset->run($this->option('seed')
                ? fn () => $this->call('db:seed', ['--class' => AccountingBooksSeeder::class, '--force' => true])
                : null);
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
