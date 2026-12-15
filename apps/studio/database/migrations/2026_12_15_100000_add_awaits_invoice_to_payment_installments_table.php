<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payment_installments', function (Blueprint $table) {
            $table->boolean('awaits_invoice')->default(false);
        });

        DB::statement(<<<'SQL'
            update payment_installments as rate set
                awaits_invoice = true,
                overdue_notified_at = null,
                overdue_reason = null,
                overdue_reminders_sent = 0,
                client_reminders_sent = 0
            where rate.invoice_id is null
                and rate.cancelled_at is null
                and exists (
                    select 1
                    from payment_installments as old
                    join invoices on invoices.id = old.invoice_id
                    where old.payment_plan_id = rate.payment_plan_id
                        and old.tenant_id = rate.tenant_id
                        and old.cancelled_at is not null
                        and old.amount = rate.amount
                        and invoices.cancellation_kind = 'correction'
                        and rate.created_at between invoices.cancelled_at - interval '1 second' and invoices.cancelled_at + interval '5 seconds'
                )
        SQL);
    }

    public function down(): void
    {
        Schema::table('payment_installments', function (Blueprint $table) {
            $table->dropColumn('awaits_invoice');
        });
    }
};
