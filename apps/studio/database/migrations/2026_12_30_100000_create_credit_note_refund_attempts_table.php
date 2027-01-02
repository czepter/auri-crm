<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('credit_note_refund_attempts', function (Blueprint $table) {
            $table->id();
            $table->tenantId();
            $table->string('request_token', 128);
            $table->foreignId('invoice_id')->constrained('invoices')->cascadeOnDelete();
            $table->foreignId('credit_note_id')->nullable()->constrained('credit_notes')->nullOnDelete();
            $table->foreignId('refund_installment_id')->nullable()->constrained('payment_installments')->nullOnDelete();
            $table->unsignedInteger('amount');
            $table->string('status', 16)->default('pending');
            $table->jsonb('steps')->default('[]');
            $table->timestampsTz();

            $table->unique(['tenant_id', 'request_token']);
            $table->index(['tenant_id', 'invoice_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('credit_note_refund_attempts');
    }
};
