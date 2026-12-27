<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('credit_notes', function (Blueprint $table) {
            $table->string('settlement_key')->nullable()->after('stripe_refund_id');
            $table->unique(['tenant_id', 'settlement_key']);
        });
    }

    public function down(): void
    {
        Schema::table('credit_notes', function (Blueprint $table) {
            $table->dropUnique(['tenant_id', 'settlement_key']);
            $table->dropColumn('settlement_key');
        });
    }
};
