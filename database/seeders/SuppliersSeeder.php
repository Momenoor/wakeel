<?php

namespace Database\Seeders;

use App\Services\Accounting\QuickBooksFolder;
use App\Services\Accounting\QuickBooksImport;
use Illuminate\Database\Seeder;

/** The suppliers of QuickBooks' Supplier Contact List (see AccountingBooksSeeder). A party of the same name is used, the others added. */
class SuppliersSeeder extends Seeder
{
    public function run(QuickBooksImport $import, QuickBooksFolder $folder): void
    {
        $done = $import->importContacts($folder->contacts(customers: false), false);

        $this->command?->info("Suppliers: {$done['added']} added, ".(count($done['ids']) - $done['added']).' already here.');
    }
}
