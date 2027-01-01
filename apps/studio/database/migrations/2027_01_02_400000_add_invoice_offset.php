<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoices', fn (Blueprint $table) => $table->integer('offset_amount')->nullable());

        DB::statement('alter table invoices add constraint invoices_offset_positive check (offset_amount is null or offset_amount >= 0)');
        DB::statement("alter table invoices add constraint invoices_no_offset_untaxed check (offset_amount is null or offset_amount = 0 or vat_mode <> 'small_business')");
    }

    public function down(): void
    {
        Schema::table('invoices', fn (Blueprint $table) => $table->dropColumn('offset_amount'));
    }
};
