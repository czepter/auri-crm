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
            $table->unsignedBigInteger('refunded_amount')->default(0)->after('applied');
        });

        Schema::table('credit_notes', function (Blueprint $table) {
            $table->boolean('refund_allocation_unclear')->default(false)->after('settlement_key');
        });

        // Backfill already-refunded Stripe credit notes only when the target
        // Stripe Checkout settlement is unambiguous; never guess across rates
        // or manual Stripe bookings, and flag unclear legacy rows for review.
        $creditNotesByInvoice = DB::table('credit_notes')
            ->whereNotNull('stripe_refund_id')
            ->where('amount', '>', 0)
            ->orderBy('id')
            ->get(['id', 'invoice_id', 'amount', 'settlement_key'])
            ->groupBy('invoice_id');

        foreach ($creditNotesByInvoice as $invoiceId => $notes) {
            $installments = DB::table('payment_installments')
                ->where('invoice_id', $invoiceId)
                ->orderBy('id')
                ->get(['id', 'public_id', 'settled_via', 'paid_amount']);

            $installmentsByPublicId = $installments->keyBy('public_id');
            $stripeInstallments = $installments->where('settled_via', 'stripe')->values();

            $settlements = DB::table('stripe_checkout_settlements as scs')
                ->join('payment_installments as pi', 'pi.id', '=', 'scs.payment_installment_id')
                ->where('pi.invoice_id', $invoiceId)
                ->where('scs.applied', true)
                ->orderBy('scs.id')
                ->select('scs.id', 'scs.payment_installment_id', 'scs.amount', 'pi.paid_amount')
                ->get();

            $settlementsByInstallment = $settlements->groupBy('payment_installment_id');
            $usedBySettlement = [];

            foreach ($notes as $note) {
                $amount = (int) $note->amount;
                $target = null;
                $unambiguousNoCheckout = false;

                if (is_string($note->settlement_key) && preg_match('/^settle:[^:]+:([^:]+)$/', $note->settlement_key, $match) === 1) {
                    $inst = $installmentsByPublicId->get($match[1]);

                    if ($inst !== null) {
                        $instSettlements = $settlementsByInstallment->get($inst->id, collect());

                        if ($instSettlements->isEmpty() && $inst->settled_via === 'stripe') {
                            $unambiguousNoCheckout = true;
                        } elseif ($instSettlements->count() === 1) {
                            $target = $instSettlements->first();
                        }
                    }
                } elseif ($settlements->isEmpty()) {
                    $unambiguousNoCheckout = true;
                } elseif ($stripeInstallments->count() === 1 && $settlements->count() === 1
                    && (int) $settlements->first()->payment_installment_id === (int) $stripeInstallments->first()->id) {
                    $target = $settlements->first();
                }

                if ($unambiguousNoCheckout) {
                    continue;
                }

                if ($target === null) {
                    DB::table('credit_notes')
                        ->where('id', $note->id)
                        ->update(['refund_allocation_unclear' => true]);

                    continue;
                }

                $cap = max(0, (int) ($target->amount ?? $target->paid_amount));
                $already = $usedBySettlement[$target->id] ?? 0;

                if ($already + $amount > $cap) {
                    DB::table('credit_notes')
                        ->where('id', $note->id)
                        ->update(['refund_allocation_unclear' => true]);

                    continue;
                }

                $usedBySettlement[$target->id] = $already + $amount;
                DB::table('stripe_checkout_settlements')
                    ->where('id', $target->id)
                    ->update(['refunded_amount' => $usedBySettlement[$target->id]]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('credit_notes', function (Blueprint $table) {
            $table->dropColumn('refund_allocation_unclear');
        });

        Schema::table('stripe_checkout_settlements', function (Blueprint $table) {
            $table->dropColumn('refunded_amount');
        });
    }
};
