<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stripe_checkout_sessions', function (Blueprint $table) {
            $table->id();
            $table->tenantId();
            $table->string('session_id');
            $table->foreignId('payment_installment_id')->constrained('payment_installments')->cascadeOnDelete();
            $table->unsignedBigInteger('amount')->nullable();
            $table->timestampTz('created_at')->useCurrent();

            $table->unique(['tenant_id', 'session_id']);
            $table->index('payment_installment_id');
        });

        DB::statement(<<<'SQL'
            INSERT INTO stripe_checkout_sessions (tenant_id, session_id, payment_installment_id, amount, created_at)
            SELECT pi.tenant_id, pi.stripe_checkout_session_id, pi.id, pi.amount, COALESCE(pi.updated_at, NOW())
            FROM payment_installments pi
            WHERE pi.stripe_checkout_session_id IS NOT NULL
            ON CONFLICT (tenant_id, session_id) DO NOTHING
        SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('stripe_checkout_sessions');
    }
};
