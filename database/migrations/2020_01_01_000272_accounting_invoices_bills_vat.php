<?php

use App\Support\ScreenPermissions;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Invoices and receivables, bills and payables, and VAT: the tax invoices, credit notes and suppliers' bills
 * (trade_documents), the money received and paid (money_entries), and the VAT of each of them until it is on a
 * return (vat_entries, vat_returns). Each enters the ledger by a voucher of its own.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->string('trn', 15)->nullable()->after('books_start_on')->comment('Tax registration number');
            $table->text('invoice_address')->nullable()->after('trn');
            $table->string('emirate', 20)->nullable()->after('invoice_address')->comment('Where its supplies are reported on the VAT return');
            $table->string('invoice_prefix', 10)->nullable()->after('emirate');
            $table->text('invoice_payment_details')->nullable()->after('invoice_prefix');
            $table->unsignedTinyInteger('vat_period_months')->default(3)->after('invoice_payment_details')->comment('1 or 3');
            $table->unsignedTinyInteger('vat_first_month')->default(1)->after('vat_period_months')->comment('Of its first quarter: 1 January, 2 February or 3 March');
            $table->foreignId('partner_id')->nullable()->after('vat_first_month')->constrained('parties')->nullOnDelete()->comment('Whose current account the office shares are credited to');
        });

        Schema::table('parties', fn (Blueprint $table) => $table->string('trn', 15)->nullable()->after('legal_name')->comment('Tax registration number'));

        Schema::table('types', fn (Blueprint $table) => $table->foreignId('income_account_id')->nullable()->constrained('ledger_accounts')->nullOnDelete()->comment('Where its fees are income; empty: Expert fees'));

        Schema::table('ledger_accounts', fn (Blueprint $table) => $table->boolean('holds_money')->default(false)->after('needs_party')->comment('A bank account, the cash box …: money is received in it and paid from it'));

        Schema::table('journal_vouchers', fn (Blueprint $table) => $table->nullableMorphs('source'));

        Schema::create('vat_returns', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->date('starts_on');
            $table->date('ends_on');
            $table->json('boxes')->comment('As they were filed');
            $table->decimal('payable', 15, 2)->comment('To pay; below zero, to be refunded');
            $table->date('filed_on');
            $table->string('reference')->nullable();
            $table->foreignId('journal_voucher_id')->nullable()->constrained('journal_vouchers')->restrictOnDelete();
            $table->foreignId('filed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['company_id', 'ends_on']);
        });

        Schema::create('trade_documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->string('kind', 20)->comment('invoice, credit_note, bill or supplier_credit');
            $table->string('status', 20)->default('draft');
            $table->boolean('is_opening')->default(false)->comment('Owed before the books started: its amount is in the opening balances');
            $table->foreignId('party_id')->constrained('parties')->restrictOnDelete();
            $table->foreignId('matter_id')->nullable()->constrained('matters')->nullOnDelete();
            $table->string('number', 60)->nullable()->comment('Ours, given when it is issued; a bill\'s, its supplier\'s');
            $table->unsignedSmallInteger('year')->nullable();
            $table->unsignedInteger('sequence')->nullable();
            $table->date('date');
            $table->date('supply_date')->nullable();
            $table->date('due_date')->nullable();
            $table->string('reference')->nullable();
            $table->text('description')->nullable();
            $table->foreignId('credits_id')->nullable()->constrained('trade_documents')->restrictOnDelete()->comment('The invoice or bill it reduces');
            $table->foreignId('fee_credit_note_id')->nullable()->constrained('fee_credit_notes')->nullOnDelete();
            $table->decimal('net', 15, 2)->default(0);
            $table->decimal('vat', 15, 2)->default(0);
            $table->decimal('total', 15, 2)->default(0);
            $table->json('snapshot')->nullable()->comment('Both sides\' names, addresses and TRNs as issued');
            $table->foreignId('journal_voucher_id')->nullable()->constrained('journal_vouchers')->restrictOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('posted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('posted_at')->nullable();
            $table->timestamps();

            $table->unique(['company_id', 'kind', 'year', 'sequence']);
            $table->index(['company_id', 'kind', 'status', 'date']);
        });

        Schema::create('trade_document_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('trade_document_id')->constrained('trade_documents')->cascadeOnDelete();
            $table->foreignId('ledger_account_id')->constrained('ledger_accounts')->restrictOnDelete();
            $table->foreignId('matter_id')->nullable()->constrained('matters')->nullOnDelete();
            // Not a foreign key: a fee deleted since is told (MatterCollections::differences()), not forgotten.
            $table->unsignedBigInteger('fee_id')->nullable()->index();
            $table->text('description');
            $table->decimal('quantity', 12, 3)->default(1);
            $table->decimal('unit_price', 15, 2);
            $table->decimal('net', 15, 2);
            $table->string('vat_code', 20)->default('standard');
            $table->decimal('vat', 15, 2)->default(0);
            $table->boolean('vat_recoverable')->default(true);
            $table->unsignedInteger('position')->default(0);
            $table->timestamps();
        });

        Schema::create('money_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->string('kind', 20)->comment('receipt or payment');
            $table->string('status', 20)->default('draft');
            $table->foreignId('party_id')->nullable()->constrained('parties')->restrictOnDelete();
            $table->foreignId('matter_id')->nullable()->constrained('matters')->nullOnDelete();
            $table->foreignId('ledger_account_id')->nullable()->constrained('ledger_accounts')->restrictOnDelete()->comment('The bank or cash account; empty when no money moves');
            $table->string('method', 20)->default('transfer');
            $table->unsignedSmallInteger('year')->nullable();
            $table->unsignedInteger('sequence')->nullable();
            $table->date('date');
            $table->string('reference')->nullable()->comment('Cheque or transfer number');
            $table->text('description')->nullable();
            $table->decimal('amount', 15, 2)->default(0);
            $table->foreignId('journal_voucher_id')->nullable()->constrained('journal_vouchers')->restrictOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->foreignId('posted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('posted_at')->nullable();
            $table->timestamps();

            $table->unique(['company_id', 'kind', 'year', 'sequence']);
            $table->index(['company_id', 'kind', 'status', 'date']);
        });

        Schema::create('money_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('money_entry_id')->constrained('money_entries')->cascadeOnDelete();
            $table->foreignId('trade_document_id')->nullable()->constrained('trade_documents')->restrictOnDelete()->comment('The invoice or bill it settles; empty: straight to the account');
            $table->foreignId('ledger_account_id')->nullable()->constrained('ledger_accounts')->restrictOnDelete();
            $table->foreignId('party_id')->nullable()->constrained('parties')->nullOnDelete();
            $table->foreignId('matter_id')->nullable()->constrained('matters')->nullOnDelete();
            // Neither a foreign key: a fee or a collection deleted since is told, not forgotten.
            $table->unsignedBigInteger('fee_id')->nullable()->index();
            $table->unsignedBigInteger('allocation_id')->nullable()->index();
            $table->decimal('allocation_amount', 15, 2)->nullable()->comment('The collection as it was recorded');
            $table->string('description')->nullable();
            $table->decimal('net', 15, 2);
            $table->string('vat_code', 20)->default('out_of_scope');
            $table->decimal('vat', 15, 2)->default(0);
            $table->boolean('vat_recoverable')->default(true);
            $table->unsignedInteger('position')->default(0);
            $table->timestamps();
        });

        Schema::create('vat_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->foreignId('journal_voucher_id')->nullable()->constrained('journal_vouchers')->restrictOnDelete()->comment('Empty: a figure from before Wakeel');
            $table->foreignId('vat_return_id')->nullable()->constrained('vat_returns')->nullOnDelete()->comment('The return it was filed on');
            $table->date('date');
            $table->string('side', 10)->comment('output or input');
            $table->string('code', 20);
            $table->decimal('net', 15, 2);
            $table->decimal('vat', 15, 2);
            $table->foreignId('party_id')->nullable()->constrained('parties')->nullOnDelete();
            $table->string('description')->nullable();
            $table->timestamps();

            $table->index(['company_id', 'vat_return_id', 'date']);
        });

        DB::table('ledger_accounts')->where('is_group', false)->whereIn('code', ['1110', '1120', '1130'])->update(['holds_money' => true]);

        // What the returns filed come to, until it is paid.
        if (! DB::table('ledger_accounts')->where('system_key', 'vat_due')->exists()) {
            $code = 2165;
            while (DB::table('ledger_accounts')->where('code', (string) $code)->exists()) {
                $code++;
            }
            DB::table('ledger_accounts')->insert([
                'code' => (string) $code,
                'name' => 'VAT due to the tax authority',
                'name_ar' => 'ضريبة القيمة المضافة المستحقة للهيئة الاتحادية للضرائب',
                'type' => 'liability',
                'parent_id' => DB::table('ledger_accounts')->where('system_key', 'vat_payable')->value('parent_id'),
                'system_key' => 'vat_due',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        // As the ledger's: whoever keeps the books prepares and posts; whoever approves vouchers approves payments.
        $keeper = ['Post:JournalVoucher'];
        $approver = ['Approve:JournalVoucher'];

        foreach (['ViewAny:TradeDocument', 'View:TradeDocument', 'ViewAny:MoneyEntry', 'View:MoneyEntry', 'View:MatterMoney', 'View:Receivables', 'View:Payables', 'View:VatReturns'] as $permission) {
            ScreenPermissions::grant($permission, [...$keeper, ...$approver]);
        }

        foreach (['Create:TradeDocument', 'Update:TradeDocument', 'Delete:TradeDocument', 'Post:TradeDocument', 'Create:MoneyEntry', 'Update:MoneyEntry', 'Delete:MoneyEntry', 'Post:MoneyEntry', 'View:QuickBooksImport', ScreenPermissions::FILE_VAT_RETURN] as $permission) {
            ScreenPermissions::grant($permission, $keeper);
        }

        foreach (['Cancel:TradeDocument', 'Approve:MoneyEntry', 'Cancel:MoneyEntry', ScreenPermissions::WITHDRAW_VAT_RETURN] as $permission) {
            ScreenPermissions::grant($permission, $approver);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('vat_entries');
        Schema::dropIfExists('money_lines');
        Schema::dropIfExists('money_entries');
        Schema::dropIfExists('trade_document_lines');
        Schema::dropIfExists('trade_documents');
        Schema::dropIfExists('vat_returns');
        DB::table('ledger_accounts')->where('system_key', 'vat_due')->whereNotIn('id', DB::table('journal_lines')->select('ledger_account_id'))->delete();
        Schema::table('journal_vouchers', fn (Blueprint $table) => $table->dropMorphs('source'));
        Schema::table('ledger_accounts', fn (Blueprint $table) => $table->dropColumn('holds_money'));
        Schema::table('types', fn (Blueprint $table) => $table->dropConstrainedForeignId('income_account_id'));
        Schema::table('parties', fn (Blueprint $table) => $table->dropColumn('trn'));
        Schema::table('companies', function (Blueprint $table) {
            $table->dropConstrainedForeignId('partner_id');
            $table->dropColumn(['trn', 'invoice_address', 'emirate', 'invoice_prefix', 'invoice_payment_details', 'vat_period_months', 'vat_first_month']);
        });
    }
};
