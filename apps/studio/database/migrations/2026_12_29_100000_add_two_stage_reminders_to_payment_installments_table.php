<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::transactionLevel() > 0) {
            DB::statement('set constraints all immediate');
        }

        Schema::table('payment_installments', function (Blueprint $table) {
            $table->timestampTz('first_reminder_sent_at')->nullable()->after('client_reminders_sent');
            $table->timestampTz('second_reminder_sent_at')->nullable()->after('first_reminder_sent_at');
            $table->timestampTz('last_reminded_at')->nullable()->after('second_reminder_sent_at');
            $table->timestampTz('reminder_automation_paused_at')->nullable()->after('last_reminded_at');
            $table->timestampTz('reminder_escalated_at')->nullable()->after('reminder_automation_paused_at');
        });

        DB::statement('alter table payment_installments drop constraint if exists payment_installments_settled_via_check');
        DB::statement("alter table payment_installments add constraint payment_installments_settled_via_check check (settled_via in ('stripe', 'transfer', 'cash', 'paypal', 'manual'))");
    }

    public function down(): void
    {
        DB::statement("update payment_installments set settled_via = 'manual' where settled_via in ('cash', 'paypal')");

        if (DB::transactionLevel() > 0) {
            DB::statement('set constraints all immediate');
        }

        DB::statement('alter table payment_installments drop constraint if exists payment_installments_settled_via_check');
        DB::statement("alter table payment_installments add constraint payment_installments_settled_via_check check (settled_via in ('stripe', 'transfer', 'manual'))");

        Schema::table('payment_installments', function (Blueprint $table) {
            $table->dropColumn([
                'first_reminder_sent_at',
                'second_reminder_sent_at',
                'last_reminded_at',
                'reminder_automation_paused_at',
                'reminder_escalated_at',
            ]);
        });
    }
};
