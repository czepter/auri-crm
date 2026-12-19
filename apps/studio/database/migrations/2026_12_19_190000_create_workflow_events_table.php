<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * AURIC-161: the outbox. A domain change writes its event row in its own
 * transaction, so a rolled-back change leaves no event and a committed one
 * cannot lose its event.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('workflow_events', function (Blueprint $table) {
            $table->id();
            $table->tenantId();
            $table->publicId();
            $table->foreignId('case_id')->constrained('cases')->cascadeOnDelete();
            $table->string('type');
            $table->jsonb('payload');
            $table->timestampTz('occurred_at');
            $table->timestampTz('dispatched_at')->nullable();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestampsTz();
        });

        DB::statement('CREATE INDEX workflow_events_pending ON workflow_events (id) WHERE dispatched_at IS NULL');
    }

    public function down(): void
    {
        Schema::dropIfExists('workflow_events');
    }
};
