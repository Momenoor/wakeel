<?php

use App\Services\MMS\ProcedureLinker;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * A progress step's wording for the report — its procedure's, on its date, with what its letter says (the meeting's
 * date, what is asked for, whom it went to) written in. Given now to the automatic steps put down as a procedure.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('matter_progress', function (Blueprint $table) {
            $table->text('wording')->nullable()->after('details');
        });

        // Never stops the update.
        try {
            ProcedureLinker::linkAll();
        } catch (Throwable $e) {
            Log::warning('Progress steps\' wording: '.$e->getMessage());
        }
    }

    public function down(): void
    {
        Schema::table('matter_progress', function (Blueprint $table) {
            $table->dropColumn('wording');
        });
    }
};
