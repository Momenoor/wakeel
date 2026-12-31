<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Plugins: JavaScript files the super administrator uploads (Settings → Plugins), each run on every page while it is on. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('js_plugins', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('file')->comment('Its path on the local disk, a new one for each file uploaded');
            $table->string('file_name')->nullable()->comment('As it was named when uploaded');
            $table->boolean('is_enabled')->default(false);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('js_plugins');
    }
};
