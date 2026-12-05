<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * An external assistant on a matter linked to the external expert they assist (their party): shown with them in
 * the matter's experts and in the minutes. A foreign key, so a merge of the expert's party carries it along.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('matter_party', function (Blueprint $table) {
            $table->foreignId('assists_party_id')->nullable()->after('parent_id')->constrained('parties')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('matter_party', function (Blueprint $table) {
            $table->dropConstrainedForeignId('assists_party_id');
        });
    }
};
