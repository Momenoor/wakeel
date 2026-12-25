<?php

use App\Services\Accounting\QuickBooksFolder;
use Database\Seeders\AccountingBooksSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The books filled in from QuickBooks' exports by the update itself, where they were put in
 * storage/app/private/quickbooks before it (AccountingBooksSeeder). Books with anything in them already are left as
 * they are.
 */
return new class extends Migration
{
    public function up(): void
    {
        $empty = collect(['journal_vouchers', 'trade_documents', 'money_entries'])->every(fn (string $table): bool => DB::table($table)->doesntExist());

        if (! config('modules.mms_accounting', true) || ! $empty || DB::table('companies')->doesntExist() || ! QuickBooksFolder::hasExports()) {
            return;
        }

        try {
            app(AccountingBooksSeeder::class)->setContainer(app())->__invoke();
        } catch (Throwable $e) {
            // A wrong or missing file does not stop the update: nothing was brought in, and the error report says why.
            report($e);
        }
    }

    public function down(): void {}
};
