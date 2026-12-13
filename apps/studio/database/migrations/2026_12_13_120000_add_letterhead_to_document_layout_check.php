<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement('alter table studio_settings drop constraint studio_settings_document_layout_check');
        DB::statement("alter table studio_settings add constraint studio_settings_document_layout_check check (document_layout in ('classic', 'minimal', 'letter', 'header_band', 'structured', 'letterhead'))");
    }

    public function down(): void
    {
        DB::statement("update studio_settings set document_layout = 'classic' where document_layout = 'letterhead'");
        DB::statement('alter table studio_settings drop constraint studio_settings_document_layout_check');
        DB::statement("alter table studio_settings add constraint studio_settings_document_layout_check check (document_layout in ('classic', 'minimal', 'letter', 'header_band', 'structured'))");
    }
};
