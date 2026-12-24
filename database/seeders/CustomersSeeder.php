<?php

namespace Database\Seeders;

use App\Services\Accounting\QuickBooksFolder;
use App\Services\Accounting\QuickBooksImport;
use Illuminate\Database\Seeder;

/** The customers of QuickBooks' Customer Contact List (see AccountingBooksSeeder). A party of the same name is used, the others added. */
class CustomersSeeder extends Seeder
{
    public function run(QuickBooksImport $import, QuickBooksFolder $folder): void
    {
        $done = $import->importContacts($folder->contacts(customers: true), true);

        $this->command?->info("Customers: {$done['added']} added, ".(count($done['ids']) - $done['added']).' already here.');
    }
}
