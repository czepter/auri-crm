<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * AURIC-147: the studio marks a case for a review request, and a workflow
 * task remembers its run so the next task of that run can wait on it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cases', function (Blueprint $table) {
            $table->timestampTz('review_marked_at')->nullable();
        });

        Schema::table('tasks', function (Blueprint $table) {
            $table->foreignId('workflow_run_id')->nullable()->constrained('workflow_runs')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('tasks', function (Blueprint $table) {
            $table->dropConstrainedForeignId('workflow_run_id');
        });

        Schema::table('cases', function (Blueprint $table) {
            $table->dropColumn('review_marked_at');
        });
    }
};
