<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('download_events', function (Blueprint $table) {
            $table->foreignId('zip_build_id')->nullable()->change();
            $table->string('asset_key')->nullable()->after('zip_build_id');
        });
    }

    public function down(): void
    {
        Schema::table('download_events', function (Blueprint $table) {
            $table->dropColumn('asset_key');
        });
    }
};
