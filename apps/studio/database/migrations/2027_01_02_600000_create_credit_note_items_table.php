<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('credit_note_items', function (Blueprint $table) {
            $table->id();
            $table->tenantId();
            $table->foreignId('credit_note_id')->constrained()->cascadeOnDelete();
            $table->foreignId('invoice_item_id')->constrained()->cascadeOnDelete();
            // The rate whose money goes back; after an offset it may sit on another invoice.
            $table->foreignId('payment_installment_id')->nullable()->constrained()->nullOnDelete();
            $table->integer('amount');
            $table->integer('refund_amount');
            $table->jsonb('tax_lines')->nullable();

            $table->unique(['credit_note_id', 'invoice_item_id', 'payment_installment_id']);
        });

        DB::statement('alter table credit_note_items add constraint credit_note_items_refund_check check (0 <= refund_amount and refund_amount <= amount)');
    }

    public function down(): void
    {
        Schema::dropIfExists('credit_note_items');
    }
};
