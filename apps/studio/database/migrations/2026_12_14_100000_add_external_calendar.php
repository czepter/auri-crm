<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->text('external_calendar_url')->nullable();
        });

        // Date ranges only: titles and descriptions of a private calendar are never stored.
        Schema::create('external_busy_ranges', function (Blueprint $table) {
            $table->id();
            $table->tenantId();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->date('starts_on');
            $table->date('ends_on');

            $table->index(['tenant_id', 'starts_on', 'ends_on']);
            $table->index('user_id');
        });

        DB::statement('alter table external_busy_ranges add constraint external_busy_ranges_range_check check (ends_on >= starts_on)');
    }

    public function down(): void
    {
        Schema::dropIfExists('external_busy_ranges');

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('external_calendar_url');
        });
    }
};
