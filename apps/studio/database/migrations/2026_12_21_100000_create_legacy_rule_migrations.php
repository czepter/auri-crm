<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * AURIC-217: where each legacy AutomationRule went, so a second migration
 * run knows what it has done and a changed rule is noticed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('legacy_rule_migrations', function (Blueprint $table) {
            $table->id();
            $table->tenantId();
            $table->foreignId('automation_rule_id')->constrained()->restrictOnDelete();
            $table->foreignId('workflow_definition_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('workflow_version_id')->nullable()->constrained()->nullOnDelete();
            $table->jsonb('node_ids')->nullable();
            $table->string('outcome');
            $table->string('note')->nullable();
            $table->char('checksum', 64);
            $table->timestampTz('migrated_at');
            $table->timestampsTz();

            $table->unique(['tenant_id', 'automation_rule_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('legacy_rule_migrations');
    }
};
