<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('studio_settings', fn (Blueprint $table) => $table->boolean('prices_include_vat')->default(false));
        Schema::table('quotes', fn (Blueprint $table) => $table->boolean('prices_include_vat')->default(false));
        Schema::table('invoices', fn (Blueprint $table) => $table->boolean('prices_include_vat')->nullable());

        // A § 19 price is the end price.
        DB::statement("update studio_settings set prices_include_vat = true where vat_mode = 'small_business'");
        DB::statement("update quotes set prices_include_vat = true where imported_at is null and (vat_mode = 'small_business' or (vat_mode is null and tenant_id in (select tenant_id from studio_settings where vat_mode = 'small_business')))");
    }

    public function down(): void
    {
        foreach (['studio_settings', 'quotes', 'invoices'] as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->dropColumn('prices_include_vat'));
        }
    }
};
