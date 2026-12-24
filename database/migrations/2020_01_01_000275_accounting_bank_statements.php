<?php

use App\Support\ScreenPermissions;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Bank reconciliation: what the bank shows on an account, line by line, against what the books have on it. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bank_statements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->restrictOnDelete();
            $table->foreignId('ledger_account_id')->constrained()->restrictOnDelete();
            $table->date('starts_on');
            $table->date('ends_on');
            $table->decimal('opening_balance', 15, 2)->comment('In the account\'s currency, as the bank shows it');
            $table->decimal('closing_balance', 15, 2);
            $table->timestamp('closed_at')->nullable()->comment('Reconciled');
            $table->foreignId('closed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['company_id', 'ledger_account_id', 'ends_on']);
        });

        // One or more lines of the bank for one or more entries of the books, of the same amount together.
        Schema::create('bank_matches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bank_statement_id')->constrained()->cascadeOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('bank_match_entries', function (Blueprint $table) {
            $table->foreignId('bank_match_id')->constrained()->cascadeOnDelete();
            $table->foreignId('journal_line_id')->unique()->constrained()->restrictOnDelete();
        });

        Schema::create('bank_statement_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bank_statement_id')->constrained()->cascadeOnDelete();
            $table->foreignId('bank_match_id')->nullable()->constrained()->nullOnDelete();
            $table->date('date');
            $table->text('description')->nullable();
            $table->string('reference')->nullable();
            $table->decimal('amount', 15, 2)->comment('In: above zero; out: below');
            $table->boolean('from_before')->default(false)->comment('Within the opening balances of the books: a cheque written before they started');
            $table->unsignedInteger('position')->default(0);
            $table->timestamps();
        });

        foreach (['ViewAny:BankStatement', 'View:BankStatement'] as $permission) {
            ScreenPermissions::grant($permission, ['Post:JournalVoucher', 'Approve:JournalVoucher']);
        }
        foreach (['Create:BankStatement', 'Update:BankStatement', 'Delete:BankStatement'] as $permission) {
            ScreenPermissions::grant($permission, ['Post:JournalVoucher']);
        }
        // Opened again once reconciled: by whoever reopens a closed month.
        ScreenPermissions::grant('Reopen:BankStatement', [ScreenPermissions::REOPEN_BOOK_MONTH]);
    }

    public function down(): void
    {
        Schema::dropIfExists('bank_statement_lines');
        Schema::dropIfExists('bank_match_entries');
        Schema::dropIfExists('bank_matches');
        Schema::dropIfExists('bank_statements');
    }
};
