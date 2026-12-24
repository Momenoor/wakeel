<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** What a company's printed invoices and receipts carry besides its address: its logo, its stamp, its email and telephone. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->string('invoice_logo')->nullable()->after('invoice_address');
            $table->string('invoice_phone')->nullable()->after('invoice_logo')->comment('As printed: "T +971 … - F +971 …"');
            $table->string('invoice_email')->nullable()->after('invoice_phone');
            $table->foreignId('invoice_stamp_id')->nullable()->after('invoice_email')->constrained('signature_stamps')->nullOnDelete()->comment('One of the office\'s shared stamps');
        });
    }

    public function down(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->dropConstrainedForeignId('invoice_stamp_id');
            $table->dropColumn(['invoice_logo', 'invoice_phone', 'invoice_email']);
        });
    }
};
