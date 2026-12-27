<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * AURIC-155: graph workflows. One JSONB graph per version; a run pins its
 * version and holds exactly one position, since a graph has no parallel
 * branches.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('workflow_definitions', function (Blueprint $table) {
            $table->id();
            $table->tenantId();
            $table->publicId();
            $table->string('key');
            $table->string('name');
            $table->string('mode')->default('draft');
            $table->string('source_template_key')->nullable();
            $table->unsignedInteger('source_template_version')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'key']);
        });

        Schema::create('workflow_versions', function (Blueprint $table) {
            $table->id();
            $table->tenantId();
            $table->publicId();
            $table->foreignId('workflow_definition_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('version');
            $table->string('status')->default('draft');
            $table->jsonb('graph');
            $table->timestampTz('validated_at')->nullable();
            $table->timestampTz('published_at')->nullable();
            $table->timestampsTz();

            $table->unique(['workflow_definition_id', 'version']);
            // Target of workflow_runs' composite foreign key.
            $table->unique(['id', 'workflow_definition_id']);
        });

        Schema::create('workflow_runs', function (Blueprint $table) {
            $table->id();
            $table->tenantId();
            $table->publicId();
            $table->foreignId('workflow_definition_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('workflow_version_id');
            $table->foreignId('case_id')->constrained('cases')->cascadeOnDelete();
            $table->string('status')->default('running');
            $table->string('current_node_id')->nullable();
            $table->timestampTz('wake_at')->nullable();
            $table->jsonb('wait_event')->nullable();
            $table->timestampTz('wait_deadline')->nullable();
            $table->string('dedupe_key');
            $table->timestampsTz();

            // The pinned version must belong to the run's own definition.
            $table->foreign(['workflow_version_id', 'workflow_definition_id'])
                ->references(['id', 'workflow_definition_id'])->on('workflow_versions')
                ->restrictOnDelete();
            $table->unique(['tenant_id', 'workflow_definition_id', 'case_id', 'dedupe_key'], 'workflow_runs_dedupe_unique');
            $table->index(['tenant_id', 'case_id']);
        });

        Schema::create('workflow_run_logs', function (Blueprint $table) {
            $table->id();
            $table->tenantId();
            $table->publicId();
            $table->foreignId('workflow_run_id')->constrained()->cascadeOnDelete();
            $table->string('node_id');
            $table->timestampTz('occurred_at');
            $table->string('result');
            $table->string('reason_code')->nullable();
            $table->text('reason_text')->nullable();
            $table->string('channel')->nullable();
            $table->string('effect_key')->nullable();
            $table->unsignedInteger('version');
            $table->timestampTz('created_at')->nullable();

            $table->unique(['tenant_id', 'effect_key']);
            $table->index(['workflow_run_id', 'occurred_at']);
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE workflow_definitions ADD CONSTRAINT workflow_definitions_mode_check
                CHECK (mode IN ('off', 'draft', 'automatic', 'paused'));
            ALTER TABLE workflow_versions ADD CONSTRAINT workflow_versions_status_check
                CHECK (status IN ('draft', 'published', 'archived'));
            ALTER TABLE workflow_versions ADD CONSTRAINT workflow_versions_published_at_check
                CHECK (status <> 'published' OR published_at IS NOT NULL);
            ALTER TABLE workflow_runs ADD CONSTRAINT workflow_runs_status_check
                CHECK (status IN ('running', 'waiting', 'done', 'stopped', 'failed'));
            ALTER TABLE workflow_run_logs ADD CONSTRAINT workflow_run_logs_result_check
                CHECK (result IN ('sent', 'draft', 'skipped', 'stopped', 'failed'));

            CREATE UNIQUE INDEX workflow_versions_one_draft ON workflow_versions (workflow_definition_id)
                WHERE status = 'draft';
            CREATE INDEX workflow_runs_open_wake_at ON workflow_runs (wake_at)
                WHERE status IN ('running', 'waiting');

            -- OR REPLACE: migrate:fresh drops tables, not standalone functions.
            CREATE OR REPLACE FUNCTION workflow_versions_freeze_published() RETURNS trigger AS $$
            BEGIN
                IF OLD.status <> 'draft' AND (
                    NEW.graph IS DISTINCT FROM OLD.graph
                    OR NEW.version <> OLD.version
                    OR NEW.workflow_definition_id <> OLD.workflow_definition_id
                    OR NEW.tenant_id <> OLD.tenant_id
                    OR NEW.validated_at IS DISTINCT FROM OLD.validated_at
                    OR NEW.published_at IS DISTINCT FROM OLD.published_at
                    OR NOT (NEW.status = OLD.status OR (OLD.status = 'published' AND NEW.status = 'archived'))
                ) THEN
                    RAISE EXCEPTION 'workflow version % is % and immutable', OLD.id, OLD.status;
                END IF;
                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;

            CREATE TRIGGER workflow_versions_freeze_published BEFORE UPDATE ON workflow_versions
                FOR EACH ROW EXECUTE FUNCTION workflow_versions_freeze_published();

            CREATE OR REPLACE FUNCTION workflow_run_logs_append_only() RETURNS trigger AS $$
            BEGIN
                RAISE EXCEPTION 'workflow run log entries are append-only';
            END;
            $$ LANGUAGE plpgsql;

            CREATE TRIGGER workflow_run_logs_append_only BEFORE UPDATE ON workflow_run_logs
                FOR EACH ROW EXECUTE FUNCTION workflow_run_logs_append_only();
        SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('workflow_run_logs');
        Schema::dropIfExists('workflow_runs');
        Schema::dropIfExists('workflow_versions');
        Schema::dropIfExists('workflow_definitions');
        DB::unprepared('DROP FUNCTION IF EXISTS workflow_versions_freeze_published(); DROP FUNCTION IF EXISTS workflow_run_logs_append_only();');
    }
};
