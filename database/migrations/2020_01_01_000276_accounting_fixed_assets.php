<?php

use App\Support\ScreenPermissions;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** The register of what the office owns, and its depreciation, a voucher a month. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fixed_assets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->restrictOnDelete();
            $table->foreignId('ledger_account_id')->constrained()->restrictOnDelete();
            $table->foreignId('accumulated_account_id')->nullable()->constrained('ledger_accounts')->restrictOnDelete()->comment('Empty: the chart\'s accumulated depreciation');
            $table->foreignId('expense_account_id')->nullable()->constrained('ledger_accounts')->restrictOnDelete()->comment('Empty: the chart\'s depreciation');
            $table->foreignId('party_id')->nullable()->constrained('parties')->nullOnDelete()->comment('Bought from');
            $table->foreignId('journal_line_id')->nullable()->constrained()->nullOnDelete()->comment('Its purchase in the books');
            $table->string('name');
            $table->string('serial_number')->nullable();
            $table->date('bought_on');
            $table->date('in_service_on')->comment('Depreciated from this month on');
            $table->decimal('cost', 15, 2);
            $table->decimal('residual', 15, 2)->default(0)->comment('What it will be worth at the end');
            $table->unsignedSmallInteger('life_months');
            $table->decimal('opening_depreciation', 15, 2)->default(0)->comment('Depreciated before the books started');
            $table->date('disposed_on')->nullable();
            $table->string('disposal_reason')->nullable();
            $table->foreignId('disposal_voucher_id')->nullable()->constrained('journal_vouchers')->restrictOnDelete();
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('depreciation_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->restrictOnDelete();
            $table->char('month', 7)->comment('YYYY-MM');
            $table->foreignId('journal_voucher_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['company_id', 'month']);
        });

        Schema::create('fixed_asset_depreciations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('depreciation_run_id')->constrained()->cascadeOnDelete();
            $table->foreignId('fixed_asset_id')->constrained()->restrictOnDelete();
            $table->decimal('amount', 15, 2);

            $table->unique(['depreciation_run_id', 'fixed_asset_id'], 'fixed_asset_depreciations_once');
        });

        if (! DB::table('ledger_accounts')->where('system_key', 'asset_disposal')->exists()) {
            $code = 4910;
            while (DB::table('ledger_accounts')->where('code', (string) $code)->exists()) {
                $code++;
            }
            DB::table('ledger_accounts')->insert([
                'code' => (string) $code,
                'name' => 'Gain or loss on assets sold',
                'name_ar' => 'أرباح أو خسائر بيع الأصول',
                'type' => 'income',
                'parent_id' => DB::table('ledger_accounts')->where('system_key', 'other_fee_income')->value('parent_id'),
                'system_key' => 'asset_disposal',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        foreach (['ViewAny:FixedAsset', 'View:FixedAsset'] as $permission) {
            ScreenPermissions::grant($permission, ['Post:JournalVoucher', 'Approve:JournalVoucher']);
        }
        foreach (['Create:FixedAsset', 'Update:FixedAsset', 'Delete:FixedAsset', 'Depreciate:FixedAsset'] as $permission) {
            ScreenPermissions::grant($permission, ['Post:JournalVoucher']);
        }
        // Taking an asset out of the books, or a month's depreciation back: by who approves vouchers.
        ScreenPermissions::grant('Dispose:FixedAsset', ['Approve:JournalVoucher']);
    }

    public function down(): void
    {
        DB::table('ledger_accounts')->where('system_key', 'asset_disposal')->whereNotIn('id', DB::table('journal_lines')->select('ledger_account_id'))->delete();
        Schema::dropIfExists('fixed_asset_depreciations');
        Schema::dropIfExists('depreciation_runs');
        Schema::dropIfExists('fixed_assets');
    }
};
