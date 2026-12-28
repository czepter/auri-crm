<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // Legacy genuine Stripe Checkout payments predate stripe_checkout_settlements;
        // backfill them so UndoInstallmentPayment and IssueCreditNote keep treating them as online settlements.
        DB::statement(<<<'SQL'
            INSERT INTO stripe_checkout_settlements (tenant_id, session_id, payment_installment_id, created_at)
            SELECT pi.tenant_id, pi.stripe_checkout_session_id, pi.id, COALESCE(pi.updated_at, NOW())
            FROM payment_installments pi
            WHERE pi.settled_via = 'stripe'
              AND pi.stripe_checkout_session_id IS NOT NULL
              AND NOT EXISTS (
                  SELECT 1
                  FROM stripe_checkout_settlements scs
                  WHERE scs.payment_installment_id = pi.id
              )
            ON CONFLICT (tenant_id, session_id) DO NOTHING
        SQL);
    }

    public function down(): void
    {
        // Deliberately empty: nothing marks which rows came from the backfill.
    }
};
