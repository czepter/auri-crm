<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $this->refuseUnknownRates();

        Schema::create('tax_rates', function (Blueprint $table) {
            $table->id();
            $table->tenantId();
            $table->string('category', 16);
            $table->unsignedInteger('rate');
            $table->date('valid_from');
            $table->timestampsTz();

            $table->unique(['tenant_id', 'category', 'valid_from']);
        });
        DB::statement("alter table tax_rates add constraint tax_rates_check check (category in ('standard', 'reduced') and rate <= 10000)");

        foreach (['catalog_items', 'package_items', 'quote_items'] as $table) {
            Schema::table($table, fn (Blueprint $blueprint) => $blueprint->string('tax_category', 16)->nullable());
            DB::statement("alter table {$table} add constraint {$table}_tax_category_check check (tax_category in ('standard', 'reduced', 'zero'))");
        }

        DB::table('catalog_items')->update(['tax_category' => 'standard']);
        foreach (['package_items', 'quote_items'] as $table) {
            // Imported quotes keep the rates on their paper and carry no category.
            DB::statement("update {$table} set tax_category = case vat_rate when 700 then 'reduced' when 0 then 'zero' else 'standard' end"
                .($table === 'quote_items' ? ' where quote_id in (select id from quotes where imported_at is null)' : ''));
        }
    }

    /** A rate that is neither the studio's, 19, 7 nor 0 % has no category; the studio assigns it. */
    private function refuseUnknownRates(): void
    {
        $unknown = [];
        foreach (['package_items' => '', 'quote_items' => ' and i.quote_id in (select id from quotes where imported_at is null)'] as $table => $own) {
            foreach (DB::select("select i.public_id, i.title, i.vat_rate from {$table} i left join studio_settings s on s.tenant_id = i.tenant_id
                where i.vat_rate is not null and i.vat_rate not in (0, 700, 1900) and i.vat_rate <> coalesce(s.vat_rate, 1900){$own}") as $row) {
                $unknown[] = "{$table} {$row->public_id} {$row->title}: {$row->vat_rate}";
            }
        }

        if ($unknown !== []) {
            throw new RuntimeException("Steuersätze ohne Satzart:\n".implode("\n", $unknown));
        }
    }

    public function down(): void
    {
        foreach (['catalog_items', 'package_items', 'quote_items'] as $table) {
            Schema::table($table, fn (Blueprint $blueprint) => $blueprint->dropColumn('tax_category'));
        }

        Schema::dropIfExists('tax_rates');
    }
};
