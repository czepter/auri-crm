<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('workflow_definitions', function (Blueprint $table) {
            $table->unsignedInteger('consecutive_failures')->default(0);
            $table->timestamp('stopped_at')->nullable();
            $table->string('stopped_reason')->nullable();
        });

        Schema::table('workflow_runs', function (Blueprint $table) {
            $table->timestamp('failure_counted_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('workflow_runs', function (Blueprint $table) {
            $table->dropColumn('failure_counted_at');
        });

        Schema::table('workflow_definitions', function (Blueprint $table) {
            $table->dropColumn(['consecutive_failures', 'stopped_at', 'stopped_reason']);
        });
    }
};
