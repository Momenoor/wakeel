<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A company's test period: entries dated from this day are taken until its books start, and cleared before they are relied on. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', fn (Blueprint $table) => $table->date('books_trial_from')->nullable()->after('books_start_on')->comment('The test period: entries from this day until the books start; empty: none'));
    }

    public function down(): void
    {
        Schema::table('companies', fn (Blueprint $table) => $table->dropColumn('books_trial_from'));
    }
};
