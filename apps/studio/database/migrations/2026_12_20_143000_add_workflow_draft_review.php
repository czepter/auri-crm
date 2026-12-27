<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** AURIC-143: why a draft went stale, who decided on it, and whether it left as Auri wrote it. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('workflow_drafts', function (Blueprint $table) {
            $table->string('stale_reason')->nullable();
            $table->boolean('sent_unchanged')->nullable();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('decided_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('workflow_drafts', function (Blueprint $table) {
            $table->dropConstrainedForeignId('decided_by');
            $table->dropColumn(['stale_reason', 'sent_unchanged', 'decided_at']);
        });
    }
};
