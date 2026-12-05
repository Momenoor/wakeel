<?php

use App\Support\ScreenPermissions;
use Database\Seeders\AccountingExpertiseProceduresSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * A matter type's procedures — what is done in its matters, which way it goes, what to note of it and the wording for
 * the report — shared by the types linked to them, offered when a step is added to a matter's progress (which keeps
 * the procedure it came from). The accounting expertise procedures put in and linked to those types; the type's
 * Procedures tab for whoever sees its custom fields.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('procedures', function (Blueprint $table) {
            $table->id();
            $table->string('section');
            $table->string('report_clause')->nullable();
            $table->string('name', 500);
            $table->string('direction', 20)->nullable();
            $table->text('summary')->nullable();
            $table->text('wording')->nullable();
            $table->string('progress_type', 40)->nullable();
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
        });

        Schema::create('procedure_type', function (Blueprint $table) {
            $table->foreignId('procedure_id')->constrained('procedures')->cascadeOnDelete();
            $table->foreignId('type_id')->constrained('types')->cascadeOnDelete();
            $table->primary(['procedure_id', 'type_id']);
        });

        Schema::table('matter_progress', function (Blueprint $table) {
            $table->foreignId('procedure_id')->nullable()->after('periodic_report_id')->constrained('procedures')->nullOnDelete();
        });

        ScreenPermissions::grant(ScreenPermissions::TYPE_PROCEDURES);

        // Never stops the update.
        try {
            AccountingExpertiseProceduresSeeder::load();
        } catch (Throwable $e) {
            Log::warning('Accounting expertise procedures: '.$e->getMessage());
        }
    }

    public function down(): void
    {
        Schema::table('matter_progress', function (Blueprint $table) {
            $table->dropConstrainedForeignId('procedure_id');
        });
        Schema::dropIfExists('procedure_type');
        Schema::dropIfExists('procedures');
    }
};
