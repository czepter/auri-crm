<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->string('vat_mode', 32)->nullable();
            $table->unsignedInteger('vat_rate')->nullable();
            $table->text('vat_note')->nullable();
        });

        DB::statement("alter table invoices add constraint invoices_vat_mode_check check (vat_mode is null or vat_mode in ('standard', 'small_business'))");
        DB::statement('alter table invoices add constraint invoices_vat_rate_check check (vat_rate is null or (vat_rate >= 0 and vat_rate <= 10000))');
    }

    public function down(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->dropColumn(['vat_mode', 'vat_rate', 'vat_note']);
        });
    }
};
