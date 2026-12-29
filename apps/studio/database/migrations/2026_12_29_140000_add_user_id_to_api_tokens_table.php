<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // No nullOnDelete FK: deleting a user must never clear user_id to null
        // and reclassify a bound token as a legacy pre-update token.
        Schema::table('api_tokens', function (Blueprint $table) {
            $table->unsignedBigInteger('user_id')->nullable()->after('tenant_id')->index();
        });
    }

    public function down(): void
    {
        Schema::table('api_tokens', function (Blueprint $table) {
            $table->dropIndex(['user_id']);
            $table->dropColumn('user_id');
        });
    }
};
