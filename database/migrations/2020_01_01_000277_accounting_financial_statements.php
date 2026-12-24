<?php

use App\Support\ScreenPermissions;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The financial statements and the profit of each matter; and where an account is on the cash flow statement. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ledger_accounts', function (Blueprint $table) {
            $table->string('cash_flow', 20)->nullable()->after('holds_money')->comment('operating, investing or financing; empty: by its place in the chart');
        });

        foreach (['View:FinancialStatements', 'View:MatterProfit'] as $permission) {
            ScreenPermissions::grant($permission, ['Post:JournalVoucher', 'Approve:JournalVoucher']);
        }
    }

    public function down(): void
    {
        Schema::table('ledger_accounts', fn (Blueprint $table) => $table->dropColumn('cash_flow'));
    }
};
