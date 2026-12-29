<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stripe_checkout_sessions', function (Blueprint $table) {
            $table->timestampTz('expired_at')->nullable()->after('amount');
        });
    }

    public function down(): void
    {
        Schema::table('stripe_checkout_sessions', function (Blueprint $table) {
            $table->dropColumn('expired_at');
        });
    }
};
