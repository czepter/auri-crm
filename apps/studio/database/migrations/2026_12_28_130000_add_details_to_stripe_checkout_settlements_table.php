<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stripe_checkout_settlements', function (Blueprint $table) {
            $table->string('payment_intent_id')->nullable()->after('payment_installment_id');
            $table->unsignedBigInteger('amount')->nullable()->after('payment_intent_id');
            $table->boolean('applied')->default(true)->after('amount');
        });

        DB::statement(<<<'SQL'
            UPDATE stripe_checkout_settlements scs
            SET payment_intent_id = COALESCE(scs.payment_intent_id, pi.payment_reference),
                amount = COALESCE(scs.amount, pi.paid_amount)
            FROM payment_installments pi
            WHERE pi.id = scs.payment_installment_id
              AND (scs.payment_intent_id IS NULL OR scs.amount IS NULL)
        SQL);
    }

    public function down(): void
    {
        Schema::table('stripe_checkout_settlements', function (Blueprint $table) {
            $table->dropColumn(['payment_intent_id', 'amount', 'applied']);
        });
    }
};
