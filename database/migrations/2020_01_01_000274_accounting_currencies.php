<?php

use App\Support\ScreenPermissions;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Other currencies in the books. The ledger stays in dirhams; an invoice, a bill, a receipt, a payment and a bank
 * account can be in another currency, and each line of the ledger keeps the amount in that currency beside its own.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('exchange_rates', function (Blueprint $table) {
            $table->id();
            $table->char('currency', 3);
            $table->date('date');
            $table->decimal('rate', 18, 8)->comment('Dirhams for one of the currency, from this day until the next rate');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['currency', 'date']);
        });

        Schema::table('ledger_accounts', fn (Blueprint $table) => $table->char('currency', 3)->nullable()->after('holds_money')->comment('Of a bank or cash account kept in another currency; empty: dirhams'));

        Schema::table('journal_lines', function (Blueprint $table) {
            $table->char('currency', 3)->nullable()->after('credit')->comment('Empty: dirhams only');
            $table->decimal('currency_amount', 15, 2)->nullable()->after('currency')->comment('In that currency: a debit above zero, a credit below');
        });

        Schema::table('trade_documents', function (Blueprint $table) {
            $table->char('currency', 3)->default('AED')->after('description');
            $table->decimal('rate', 18, 8)->default(1)->after('currency')->comment('Dirhams for one of its currency');
            $table->decimal('base_net', 15, 2)->default(0)->after('total')->comment('In dirhams');
            $table->decimal('base_vat', 15, 2)->default(0)->after('base_net')->comment('In dirhams');
            $table->decimal('base_total', 15, 2)->default(0)->after('base_vat')->comment('In dirhams');
        });

        Schema::table('money_entries', function (Blueprint $table) {
            $table->char('currency', 3)->default('AED')->after('description')->comment('Its bank account\'s');
            $table->decimal('rate', 18, 8)->default(1)->after('currency')->comment('Dirhams for one of its currency');
            $table->decimal('base_amount', 15, 2)->default(0)->after('amount')->comment('In dirhams');
        });

        Schema::table('money_lines', function (Blueprint $table) {
            $table->decimal('counter_amount', 15, 2)->nullable()->after('net')->comment('In the currency of the invoice or the account it goes to, when that is another');
            $table->decimal('base_settled', 15, 2)->nullable()->after('counter_amount')->comment('What it took off the invoice, in dirhams at the invoice\'s own rate');
        });

        DB::table('trade_documents')->update(['base_net' => DB::raw('net'), 'base_vat' => DB::raw('vat'), 'base_total' => DB::raw('total')]);
        DB::table('money_entries')->update(['base_amount' => DB::raw('amount')]);

        if (! DB::table('ledger_accounts')->where('system_key', 'exchange_differences')->exists()) {
            $code = 5440;
            while (DB::table('ledger_accounts')->where('code', (string) $code)->exists()) {
                $code++;
            }
            DB::table('ledger_accounts')->insert([
                'code' => (string) $code,
                'name' => 'Exchange gains and losses',
                'name_ar' => 'أرباح وخسائر فروق العملة',
                'type' => 'expense',
                'parent_id' => DB::table('ledger_accounts')->where('system_key', 'bank_charges')->value('parent_id'),
                'system_key' => 'exchange_differences',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        foreach (['ViewAny:ExchangeRate', 'View:ExchangeRate'] as $permission) {
            ScreenPermissions::grant($permission, ['Post:JournalVoucher', 'Approve:JournalVoucher']);
        }
        foreach (['Create:ExchangeRate', 'Update:ExchangeRate', 'Delete:ExchangeRate'] as $permission) {
            ScreenPermissions::grant($permission, ['Post:JournalVoucher']);
        }
    }

    public function down(): void
    {
        DB::table('ledger_accounts')->where('system_key', 'exchange_differences')->whereNotIn('id', DB::table('journal_lines')->select('ledger_account_id'))->delete();
        Schema::table('money_lines', fn (Blueprint $table) => $table->dropColumn(['counter_amount', 'base_settled']));
        Schema::table('money_entries', fn (Blueprint $table) => $table->dropColumn(['currency', 'rate', 'base_amount']));
        Schema::table('trade_documents', fn (Blueprint $table) => $table->dropColumn(['currency', 'rate', 'base_net', 'base_vat', 'base_total']));
        Schema::table('journal_lines', fn (Blueprint $table) => $table->dropColumn(['currency', 'currency_amount']));
        Schema::table('ledger_accounts', fn (Blueprint $table) => $table->dropColumn('currency'));
        Schema::dropIfExists('exchange_rates');
    }
};
