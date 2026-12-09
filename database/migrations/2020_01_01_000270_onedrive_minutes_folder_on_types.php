<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A matter type's own folder, inside the matter's OneDrive folder, for the PDF of its finalised minutes; empty: the
 * one in the OneDrive settings.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('types', function (Blueprint $table) {
            $table->string('onedrive_minutes', 500)->nullable()->after('onedrive_signed_minutes')->comment('Folder for finalised minutes, with placeholders; empty: the default');
        });
    }

    public function down(): void
    {
        Schema::table('types', function (Blueprint $table) {
            $table->dropColumn('onedrive_minutes');
        });
    }
};
