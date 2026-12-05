<?php

use App\Models\Procedure;
use App\Services\MMS\ProcedureLinker;
use Database\Seeders\AccountingExpertiseProceduresSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * A procedure done by a step Wakeel records by itself (a letter sent — of some templates —, a meeting held, its minutes
 * sent, the initial report …): such steps are put down as it. The accounting expertise procedures given theirs, and the
 * steps there are linked where they can be.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('procedures', function (Blueprint $table) {
            $table->string('system_step', 40)->nullable()->after('progress_type');
            $table->json('letter_templates')->nullable()->after('system_step');
        });

        // Never stops the update.
        try {
            foreach (AccountingExpertiseProceduresSeeder::SYSTEM_STEPS as $name => $step) {
                Procedure::query()->where('name', $name)->whereNull('system_step')->update(['system_step' => $step->value]);
            }

            ProcedureLinker::linkAll();
        } catch (Throwable $e) {
            Log::warning('Procedures\' system steps: '.$e->getMessage());
        }
    }

    public function down(): void
    {
        Schema::table('procedures', function (Blueprint $table) {
            $table->dropColumn(['system_step', 'letter_templates']);
        });
    }
};
