<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Added earlier by 2026_12_20_115000 on every database that has not run this yet.
        if (Schema::hasColumn('workflow_versions', 'source_template_version')) {
            return;
        }

        Schema::table('workflow_versions', function (Blueprint $table) {
            $table->unsignedInteger('source_template_version')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('workflow_versions', function (Blueprint $table) {
            $table->dropColumn('source_template_version');
        });
    }
};
