<?php

use App\Enums\LetterTemplateCategories;
use App\Services\Accounting\BookPrint;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Invoices, credit notes and receipts printed in designs edited like the letters', and the matter a movement at the bank is of. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('letter_templates', fn (Blueprint $table) => $table->foreignId('company_id')->nullable()->constrained()->nullOnDelete()->comment('An invoice\'s or a receipt\'s design: this company\'s only'));
        Schema::table('bank_statement_lines', fn (Blueprint $table) => $table->foreignId('matter_id')->nullable()->after('bank_match_id')->constrained()->nullOnDelete());

        // In the font the office's invoices were in, where it was uploaded.
        $font = DB::table('letter_fonts')->where('name', 'like', 'cali%')->orderBy('id')->value('id');

        foreach (LetterTemplateCategories::ofTheBooks() as $category) {
            $slug = str_replace('_', '-', $category->value);

            for ($i = 2; DB::table('letter_templates')->where('slug', $slug)->exists(); $i++) {
                $slug = str_replace('_', '-', $category->value).'-'.$i;
            }

            DB::table('letter_templates')->insert([
                ...BookPrint::starter($category),
                'slug' => $slug,
                'category' => $category->value,
                'placeholders' => '[]',
                'inputs' => '[]',
                'letter_font_id' => $font,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        DB::table('letter_templates')->whereIn('category', array_column(LetterTemplateCategories::ofTheBooks(), 'value'))->delete();
        Schema::table('bank_statement_lines', fn (Blueprint $table) => $table->dropConstrainedForeignId('matter_id'));
        Schema::table('letter_templates', fn (Blueprint $table) => $table->dropConstrainedForeignId('company_id'));
    }
};
