<?php

namespace Database\Seeders;

use App\Services\Accounting\QuickBooksFolder;
use App\Services\Accounting\QuickBooksImport;
use Illuminate\Database\Seeder;

/**
 * The chart of accounts from QuickBooks' Account Listing (see AccountingBooksSeeder). Run again, only the accounts
 * opened since are added; one here already is left as it is.
 */
class ChartOfAccountsSeeder extends Seeder
{
    public function run(QuickBooksImport $import, QuickBooksFolder $folder): void
    {
        $accounts = $folder->accounts();
        $count = $import->chartIsTheirs($accounts)
            ? $import->addAccounts($accounts)
            : $import->importChart($accounts, $import->suggest($accounts));

        $this->command?->info("Chart of accounts: {$count} added.");
    }
}
