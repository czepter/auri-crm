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

        // Backfill already-refunded Stripe credit notes across each invoice's applied Stripe settlements in order.
        $creditedInvoices = DB::table('credit_notes')
            ->select('invoice_id', DB::raw('SUM(amount) AS total_refunded'))
            ->whereNotNull('stripe_refund_id')
            ->groupBy('invoice_id')
            ->get();

        foreach ($creditedInvoices as $row) {
            $remaining = (int) $row->total_refunded;

            if ($remaining <= 0) {
                continue;
            }

            $settlements = DB::table('stripe_checkout_settlements as scs')
                ->join('payment_installments as pi', 'pi.id', '=', 'scs.payment_installment_id')
                ->where('pi.invoice_id', $row->invoice_id)
                ->where('scs.applied', true)
                ->orderBy('scs.id')
                ->select('scs.id', 'scs.amount', 'pi.paid_amount')
                ->get();

            foreach ($settlements as $settlement) {
                if ($remaining <= 0) {
                    break;
                }

                $cap = (int) ($settlement->amount ?? $settlement->paid_amount);
                $used = min($remaining, max(0, $cap));

                if ($used > 0) {
                    DB::table('stripe_checkout_settlements')
                        ->where('id', $settlement->id)
                        ->update(['refunded_amount' => $used]);
                    $remaining -= $used;
                }
            }
        }
    }

    public function down(): void
    {
        Schema::table('stripe_checkout_settlements', function (Blueprint $table) {
            $table->dropColumn('refunded_amount');
        });
    }
};
