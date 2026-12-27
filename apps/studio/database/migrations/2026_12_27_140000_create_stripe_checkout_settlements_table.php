<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stripe_checkout_settlements', function (Blueprint $table) {
            $table->id();
            $table->tenantId();
            $table->string('session_id');
            $table->foreignId('payment_installment_id')->constrained('payment_installments')->cascadeOnDelete();
            $table->timestampTz('created_at')->useCurrent();

            $table->unique(['tenant_id', 'session_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stripe_checkout_settlements');
    }
};
