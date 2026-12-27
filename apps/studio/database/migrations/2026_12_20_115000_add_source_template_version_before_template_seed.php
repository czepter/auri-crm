<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * AURIC-375: the template seeds below run today's SeedWorkflowTemplates, which
 * writes this column. A database that already ran 2026_12_21_120000 has it.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('workflow_versions', 'source_template_version')) {
            return;
        }

        Schema::table('workflow_versions', function (Blueprint $table) {
            $table->unsignedInteger('source_template_version')->nullable();
        });
    }
};
