<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // Legacy genuine Stripe Checkout payments predate stripe_checkout_settlements;
        // only backfill provably actorless Checkout settlements (paid, pi_-reference, audit without staff actor)
        // so open Checkout sessions with manual Stripe bookings stay undoable/creditable and never drop a later Checkout payment.
        DB::statement(<<<'SQL'
            INSERT INTO stripe_checkout_settlements (tenant_id, session_id, payment_installment_id, created_at)
            SELECT pi.tenant_id, pi.stripe_checkout_session_id, pi.id, COALESCE(pi.updated_at, NOW())
            FROM payment_installments pi
            WHERE pi.settled_via = 'stripe'
              AND pi.status = 'paid'
              AND pi.stripe_checkout_session_id IS NOT NULL
              AND pi.payment_reference LIKE 'pi\_%' ESCAPE '\'
              AND EXISTS (
                  SELECT 1
                  FROM audit_logs al
                  WHERE al.tenant_id = pi.tenant_id
                    AND al.event = 'payment_installment.paid'
                    AND al.subject = pi.public_id
                    AND al.actor_id IS NULL
                    AND al.context->>'method' = 'stripe'
                    AND al.context->>'reference' = pi.payment_reference
              )
              AND NOT EXISTS (
                  SELECT 1
                  FROM audit_logs al_manual
                  WHERE al_manual.tenant_id = pi.tenant_id
                    AND al_manual.event = 'payment_installment.paid'
                    AND al_manual.subject = pi.public_id
                    AND al_manual.actor_id IS NOT NULL
                    AND al_manual.context->>'reference' = pi.payment_reference
              )
              AND NOT EXISTS (
                  SELECT 1
                  FROM audit_logs al_api
                  WHERE al_api.tenant_id = pi.tenant_id
                    AND al_api.event = 'api_token.call'
                    AND al_api.context->>'method' = 'POST'
                    AND al_api.created_at BETWEEN (
                        SELECT MAX(al_t.created_at)
                        FROM audit_logs al_t
                        WHERE al_t.tenant_id = pi.tenant_id
                          AND al_t.event = 'payment_installment.paid'
                          AND al_t.subject = pi.public_id
                          AND al_t.actor_id IS NULL
                          AND al_t.context->>'method' = 'stripe'
                          AND al_t.context->>'reference' = pi.payment_reference
                    ) - INTERVAL '5 seconds' AND (
                        SELECT MAX(al_t.created_at)
                        FROM audit_logs al_t
                        WHERE al_t.tenant_id = pi.tenant_id
                          AND al_t.event = 'payment_installment.paid'
                          AND al_t.subject = pi.public_id
                          AND al_t.actor_id IS NULL
                          AND al_t.context->>'method' = 'stripe'
                          AND al_t.context->>'reference' = pi.payment_reference
                    ) + INTERVAL '5 seconds'
              )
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
