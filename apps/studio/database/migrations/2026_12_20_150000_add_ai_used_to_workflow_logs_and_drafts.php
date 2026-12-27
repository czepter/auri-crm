<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // AURIC-173: WF-7 reports "sent unchanged" with and without AI apart.
    public function up(): void
    {
        Schema::table('workflow_run_logs', function (Blueprint $table) {
            $table->boolean('ai_used')->default(false);
        });

        Schema::table('workflow_drafts', function (Blueprint $table) {
            $table->boolean('ai_used')->default(false);
            $table->string('ai_notice')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('workflow_drafts', function (Blueprint $table) {
            $table->dropColumn(['ai_used', 'ai_notice']);
        });

        Schema::table('workflow_run_logs', function (Blueprint $table) {
            $table->dropColumn('ai_used');
        });
    }
};
