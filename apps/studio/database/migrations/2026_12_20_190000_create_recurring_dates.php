<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * AURIC-150: a yearly date on a case (Hochzeitstag, Geburtstag), its year the
 * first one. A yearly run remembers which occurrence it serves.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('recurring_dates', function (Blueprint $table) {
            $table->id();
            $table->tenantId();
            $table->publicId();
            $table->foreignId('case_id')->constrained('cases')->cascadeOnDelete();
            $table->string('kind');
            $table->date('date');
            $table->timestampsTz();

            $table->index(['tenant_id', 'kind']);
        });

        Schema::table('workflow_runs', function (Blueprint $table) {
            $table->foreignId('recurring_date_id')->nullable()->constrained('recurring_dates')->nullOnDelete();
            $table->date('occurs_on')->nullable();
            $table->unsignedSmallInteger('occurrence')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('workflow_runs', function (Blueprint $table) {
            $table->dropConstrainedForeignId('recurring_date_id');
            $table->dropColumn(['occurs_on', 'occurrence']);
        });

        Schema::dropIfExists('recurring_dates');
    }
};
