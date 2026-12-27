<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * AURIC-157: a worker leases a run before it moves it. `effect_node_id` is
 * set before an action's side effect and cleared once its log row exists;
 * a run found with it still set crashed mid-step and is not retried.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('workflow_runs', function (Blueprint $table) {
            $table->uuid('lease_owner')->nullable();
            $table->timestampTz('leased_until')->nullable();
            $table->unsignedSmallInteger('failures')->default(0);
            $table->string('effect_node_id')->nullable();
        });

        Schema::table('studio_settings', function (Blueprint $table) {
            $table->boolean('workflows_paused')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('workflow_runs', function (Blueprint $table) {
            $table->dropColumn(['lease_owner', 'leased_until', 'failures', 'effect_node_id']);
        });

        Schema::table('studio_settings', function (Blueprint $table) {
            $table->dropColumn('workflows_paused');
        });
    }
};
