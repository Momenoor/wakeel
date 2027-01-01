<?php

use App\Enums\LetterTemplateCategories;
use App\Support\ScreenPermissions;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** What the office sells and buys, to fill a line of an invoice or a bill with; and the template an invoice is printed in, with bank details of its own. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('trade_items', function (Blueprint $table) {
            $table->id();
            $table->boolean('is_sale')->comment('Sold, on invoices; or bought, on bills');
            $table->string('name');
            $table->text('description')->nullable()->comment('What a line starts with; empty: its name');
            $table->foreignId('ledger_account_id')->nullable()->constrained()->nullOnDelete();
            $table->string('vat_code', 20)->nullable()->comment('Empty: the line keeps its own');
            $table->boolean('vat_recoverable')->default(true)->comment('Of one bought');
            $table->decimal('unit_price', 15, 2)->nullable()->comment('In dirhams; empty: typed on the line');
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['is_sale', 'name']);
        });

        Schema::table('trade_document_lines', fn (Blueprint $table) => $table->foreignId('trade_item_id')->nullable()->after('ledger_account_id')->constrained()->nullOnDelete());
        Schema::table('trade_documents', fn (Blueprint $table) => $table->foreignId('letter_template_id')->nullable()->after('emirate')->constrained()->nullOnDelete()->comment('What it is printed in; empty: the usual one'));
        Schema::table('letter_templates', fn (Blueprint $table) => $table->text('bank_details')->nullable()->after('company_id')->comment('On an invoice in this design; empty: the company\'s'));

        $this->markTheUsual();

        foreach (['ViewAny:TradeItem', 'View:TradeItem'] as $permission) {
            ScreenPermissions::grant($permission, ['Post:JournalVoucher', 'Approve:JournalVoucher']);
        }
        foreach (['Create:TradeItem', 'Update:TradeItem', 'Delete:TradeItem'] as $permission) {
            ScreenPermissions::grant($permission, ['Post:JournalVoucher']);
        }
    }

    /** Of several designs the newest was printed. Now the one marked is, else the oldest: the one in use is marked. */
    private function markTheUsual(): void
    {
        foreach (array_column(LetterTemplateCategories::ofTheBooks(), 'value') as $category) {
            $designs = DB::table('letter_templates')->where('category', $category)->where('is_active', true)->orderByDesc('is_default')->orderByDesc('id')->get(['id', 'company_id'])->groupBy(fn (object $design): int => (int) $design->company_id);

            if ($designs->every(fn ($ofOne): bool => $ofOne->count() === 1)) {
                continue;
            }

            DB::table('letter_templates')->where('category', $category)->update(['is_default' => false]);
            DB::table('letter_templates')->whereIn('id', $designs->map(fn ($ofOne): int => (int) $ofOne->first()->id)->all())->update(['is_default' => true]);
        }
    }

    public function down(): void
    {
        Schema::table('letter_templates', fn (Blueprint $table) => $table->dropColumn('bank_details'));
        Schema::table('trade_documents', fn (Blueprint $table) => $table->dropConstrainedForeignId('letter_template_id'));
        Schema::table('trade_document_lines', fn (Blueprint $table) => $table->dropConstrainedForeignId('trade_item_id'));
        Schema::dropIfExists('trade_items');
    }
};
