<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('credit_notes', function (Blueprint $table) {
            $table->timestampTz('stripe_refund_skipped_at')->nullable()->after('refund_allocation_unclear');
            $table->foreignId('stripe_refund_skipped_by')
                ->nullable()
                ->after('stripe_refund_skipped_at')
                ->constrained('users')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('credit_notes', function (Blueprint $table) {
            $table->dropConstrainedForeignId('stripe_refund_skipped_by');
            $table->dropColumn('stripe_refund_skipped_at');
        });
    }
};
