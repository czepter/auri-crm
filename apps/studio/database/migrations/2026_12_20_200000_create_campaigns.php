<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * AURIC-151: the studio's campaign dates (Weihnachts-Minisessions), and the
 * key that makes a studio workflow's task once per quarter, year or campaign.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('campaigns', function (Blueprint $table) {
            $table->id();
            $table->tenantId();
            $table->publicId();
            $table->string('name');
            $table->date('date');
            $table->string('project_type_key')->nullable();
            $table->unsignedSmallInteger('active_within_months')->nullable();
            $table->timestampsTz();
        });

        Schema::table('tasks', function (Blueprint $table) {
            $table->string('workflow_effect_key')->nullable();
            $table->unique(['tenant_id', 'workflow_effect_key']);
        });
    }

    public function down(): void
    {
        Schema::table('tasks', function (Blueprint $table) {
            $table->dropUnique(['tenant_id', 'workflow_effect_key']);
            $table->dropColumn('workflow_effect_key');
        });

        Schema::dropIfExists('campaigns');
    }
};
