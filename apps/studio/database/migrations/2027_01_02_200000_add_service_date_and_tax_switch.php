<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoices', fn (Blueprint $table) => $table->date('service_on')->nullable());
        Schema::table('studio_settings', fn (Blueprint $table) => $table->date('taxed_since')->nullable());

        DB::statement("alter table studio_settings add constraint studio_settings_taxed_stays check (taxed_since is null or vat_mode = 'standard')");
        DB::unprepared(<<<'SQL'
            create or replace function studio_settings_keep_taxed_since() returns trigger language plpgsql as $$
            begin
                if old.taxed_since is not null and new.taxed_since is distinct from old.taxed_since then
                    raise exception 'taxed_since is final';
                end if;
                return new;
            end $$;
            create trigger studio_settings_taxed_since before update on studio_settings
                for each row execute function studio_settings_keep_taxed_since();
        SQL);
    }

    public function down(): void
    {
        DB::unprepared('drop trigger studio_settings_taxed_since on studio_settings; drop function studio_settings_keep_taxed_since();');
        DB::statement('alter table studio_settings drop constraint studio_settings_taxed_stays');
        Schema::table('studio_settings', fn (Blueprint $table) => $table->dropColumn('taxed_since'));
        Schema::table('invoices', fn (Blueprint $table) => $table->dropColumn('service_on'));
    }
};
