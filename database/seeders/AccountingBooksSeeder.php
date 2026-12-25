<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * The books as QuickBooks has them: chart of accounts, customers, suppliers and opening balances
 * (`php artisan db:seed --class=AccountingBooksSeeder`). All of it, or nothing when one step cannot be done.
 *
 * The figures are not here: they are read from QuickBooks' exports in storage/app/private/quickbooks (QuickBooksFolder)
 * — Account Listing, Customer and Supplier Contact List, Trial Balance as of the day before the books start. To bring
 * the books up to date, put newer exports there and run it again. The update that brought migration 281 runs it by
 * itself; `php artisan accounting:reset --seed` empties the books and runs it.
 */
class AccountingBooksSeeder extends Seeder
{
    public function run(): void
    {
        DB::transaction(fn () => $this->call([
            ChartOfAccountsSeeder::class,
            CustomersSeeder::class,
            SuppliersSeeder::class,
            OpeningBalancesSeeder::class,
        ]));
    }
}
