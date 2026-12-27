<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** AURIC-217: which system schedules the studio's automations, and since when it is the workflows. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('studio_settings', function (Blueprint $table) {
            $table->string('scheduling_engine')->default('legacy');
            $table->timestampTz('scheduling_cutover_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('studio_settings', function (Blueprint $table) {
            $table->dropColumn(['scheduling_engine', 'scheduling_cutover_at']);
        });
    }
};
