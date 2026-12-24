<?php

use App\Services\Accounting\StartingChart;
use App\Support\ScreenPermissions;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The accounting module's ledger: one chart of accounts shared by the office's companies, each company's journal
 * vouchers and their lines, and the months of its books closed. A company's books start on a date of its own
 * (books_start_on); with none, nothing is posted to it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->date('books_start_on')->nullable()->after('payroll_bank_fee_amount')->comment('The first day of its books; its opening balances are dated the day before');
        });

        Schema::create('ledger_accounts', function (Blueprint $table) {
            $table->id();
            $table->string('code', 20)->unique();
            $table->string('name');
            $table->string('name_ar')->nullable();
            $table->string('type', 20)->index()->comment('asset, liability, equity, income or expense');
            $table->foreignId('parent_id')->nullable()->constrained('ledger_accounts')->restrictOnDelete();
            $table->boolean('is_group')->default(false)->comment('A heading: nothing is posted to it');
            $table->boolean('needs_party')->default(false)->comment('Each entry names whose it is: a partner, an employee');
            $table->boolean('is_active')->default(true);
            $table->string('system_key', 40)->nullable()->unique()->comment('An account Wakeel posts to by itself');
            $table->text('notes')->nullable();
            $table->timestamps();
        });

        Schema::create('journal_vouchers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->string('kind', 20)->default('manual')->comment('manual, opening or reversal');
            $table->string('status', 20)->default('draft')->index();
            $table->date('date');
            $table->unsignedSmallInteger('year')->nullable()->comment('With the sequence, its number: given when posted');
            $table->unsignedInteger('sequence')->nullable();
            $table->string('reference')->nullable();
            $table->text('description');
            $table->foreignId('reverses_id')->nullable()->unique()->constrained('journal_vouchers')->restrictOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->foreignId('posted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('posted_at')->nullable();
            $table->timestamps();

            $table->unique(['company_id', 'year', 'sequence']);
            $table->index(['company_id', 'status', 'date']);
        });

        Schema::create('journal_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('journal_voucher_id')->constrained('journal_vouchers')->cascadeOnDelete();
            $table->foreignId('ledger_account_id')->constrained('ledger_accounts')->restrictOnDelete();
            $table->foreignId('matter_id')->nullable()->constrained('matters')->nullOnDelete();
            $table->foreignId('party_id')->nullable()->constrained('parties')->nullOnDelete();
            $table->string('description')->nullable();
            $table->decimal('debit', 15, 2)->default(0);
            $table->decimal('credit', 15, 2)->default(0);
            $table->unsignedInteger('position')->default(0);
            $table->timestamps();
        });

        Schema::create('book_months', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->char('month', 7)->comment('YYYY-MM');
            $table->timestamp('closed_at')->nullable()->comment('Empty: open again');
            $table->foreignId('closed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reopened_at')->nullable();
            $table->foreignId('reopened_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('reopen_reason')->nullable();
            $table->timestamps();

            $table->unique(['company_id', 'month']);
        });

        app(StartingChart::class)->install();

        // Whoever prepares the payroll keeps the books; whoever releases it for Finance approves what they enter.
        $keeper = ['Generate:PayrollRun'];
        $approver = ['FinanceApprove:PayrollRun'];

        foreach (['ViewAny:LedgerAccount', 'View:LedgerAccount', 'ViewAny:JournalVoucher', 'View:JournalVoucher', 'View:TrialBalance', 'View:GeneralLedger', 'View:BookMonths'] as $permission) {
            ScreenPermissions::grant($permission, [...$keeper, ...$approver]);
        }

        foreach (['Create:LedgerAccount', 'Update:LedgerAccount', 'Delete:LedgerAccount', 'Create:JournalVoucher', 'Update:JournalVoucher', 'Delete:JournalVoucher', 'Post:JournalVoucher', ScreenPermissions::CLOSE_BOOK_MONTH] as $permission) {
            ScreenPermissions::grant($permission, $keeper);
        }

        foreach (['Approve:JournalVoucher', 'Reverse:JournalVoucher', ScreenPermissions::REOPEN_BOOK_MONTH] as $permission) {
            ScreenPermissions::grant($permission, $approver);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('book_months');
        Schema::dropIfExists('journal_lines');
        Schema::dropIfExists('journal_vouchers');
        // SQLite does not drop a table whose rows hold on to each other.
        DB::table('ledger_accounts')->update(['parent_id' => null]);
        Schema::dropIfExists('ledger_accounts');
        Schema::table('companies', fn (Blueprint $table) => $table->dropColumn('books_start_on'));
    }
};
