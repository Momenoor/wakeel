<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** What an electronic invoice needs of each side beyond the printed one, and why a credit note is issued. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', fn (Blueprint $table) => $table->json('e_invoice')->nullable()->after('invoice_payment_details')->comment('App\Support\EInvoiceParty'));
        Schema::table('parties', fn (Blueprint $table) => $table->json('e_invoice')->nullable()->after('trn')->comment('App\Support\EInvoiceParty'));
        Schema::table('trade_documents', fn (Blueprint $table) => $table->string('credit_reason', 20)->nullable()->after('credits_id')->comment('App\Enums\CreditReason, in the words of the VAT law'));
    }

    public function down(): void
    {
        Schema::table('trade_documents', fn (Blueprint $table) => $table->dropColumn('credit_reason'));
        Schema::table('parties', fn (Blueprint $table) => $table->dropColumn('e_invoice'));
        Schema::table('companies', fn (Blueprint $table) => $table->dropColumn('e_invoice'));
    }
};
