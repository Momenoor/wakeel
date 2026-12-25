<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Which VAT return a payment is of. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('money_entries', fn (Blueprint $table) => $table->foreignId('vat_return_id')->nullable()->constrained('vat_returns')->nullOnDelete()->comment('The return it pays'));
    }

    public function down(): void
    {
        Schema::table('money_entries', fn (Blueprint $table) => $table->dropConstrainedForeignId('vat_return_id'));
    }
};
