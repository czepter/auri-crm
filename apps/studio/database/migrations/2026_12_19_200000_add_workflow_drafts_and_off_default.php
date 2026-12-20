<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** AURIC-142: a new studio starts with every workflow off; a mail in draft mode waits as a draft row. */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("ALTER TABLE workflow_definitions ALTER COLUMN mode SET DEFAULT 'off'");

        Schema::create('workflow_drafts', function (Blueprint $table) {
            $table->id();
            $table->tenantId();
            $table->publicId();
            $table->foreignId('workflow_run_id')->constrained()->cascadeOnDelete();
            $table->foreignId('case_id')->constrained('cases')->cascadeOnDelete();
            $table->string('node_id');
            $table->string('effect_key');
            $table->string('channel');
            $table->string('subject')->nullable();
            $table->text('body');
            $table->jsonb('contact_ids');
            $table->jsonb('missing');
            $table->string('status')->default('open');
            $table->timestampsTz();

            $table->unique(['tenant_id', 'effect_key']);
            $table->index(['tenant_id', 'status']);
        });

        DB::statement("ALTER TABLE workflow_drafts ADD CONSTRAINT workflow_drafts_status_check CHECK (status IN ('open', 'sent', 'discarded'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('workflow_drafts');
        DB::statement("ALTER TABLE workflow_definitions ALTER COLUMN mode SET DEFAULT 'draft'");
    }
};
