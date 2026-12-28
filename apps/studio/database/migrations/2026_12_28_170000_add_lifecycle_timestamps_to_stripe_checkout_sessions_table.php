<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stripe_checkout_sessions', function (Blueprint $table) {
            $table->timestampTz('processing_at')->nullable()->after('expired_at');
            $table->timestampTz('failed_at')->nullable()->after('processing_at');
        });
    }

    public function down(): void
    {
        Schema::table('stripe_checkout_sessions', function (Blueprint $table) {
            $table->dropColumn(['processing_at', 'failed_at']);
        });
    }
};
