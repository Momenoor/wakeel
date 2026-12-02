<?php

use App\Support\ScreenPermissions;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Each WhatsApp message sent about a matter's request — to whom, by whom (none: sent on its own), and what
 * became of it: sent, delivered, read or failed, as Meta's webhook says. Shown on the request and in the
 * matter's WhatsApp tab, for whoever could already see the matter.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('whatsapp_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('matter_id')->nullable()->constrained('matters')->cascadeOnDelete();
            $table->foreignId('matter_request_id')->nullable()->constrained('matter_requests')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete()->comment('the recipient');
            $table->string('phone', 30)->nullable()->comment('their WhatsApp number, as WhatsApp writes it');
            $table->string('purpose', 30)->comment('new_request | report_review | request_decision');
            $table->string('template')->nullable()->comment('the Meta template it was sent on');
            $table->string('message_id')->nullable()->index()->comment("Meta's id (wamid): its status updates refer to it");
            $table->string('status', 20)->default('pending')->comment('pending | sent | delivered | read | failed');
            $table->text('error')->nullable();
            $table->foreignId('sent_by')->nullable()->constrained('users')->nullOnDelete()->comment('who sent it by hand; none: sent on its own');
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamp('read_at')->nullable();
            $table->timestamp('failed_at')->nullable();
            $table->timestamps();
        });

        ScreenPermissions::grant(ScreenPermissions::MATTER_WHATSAPP_TAB);
    }

    public function down(): void
    {
        Schema::dropIfExists('whatsapp_messages');
        DB::table('permissions')->where('name', ScreenPermissions::MATTER_WHATSAPP_TAB)->delete();
    }
};
