<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A studio created from now on starts in Germany's zone instead of the
 * server's. Existing rows keep what they have, including a stored UTC.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("ALTER TABLE studio_settings ALTER COLUMN timezone SET DEFAULT 'Europe/Berlin'");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE studio_settings ALTER COLUMN timezone DROP DEFAULT');
    }
};
