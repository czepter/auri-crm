<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * An invoice a previous system issued is a row of its own kind: imported_at
 * marks it, tax_lines freezes its VAT, the file columns hold the uploaded
 * original. Old and new number ranges may overlap, so the unique index on
 * (tenant_id, number) splits in two.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->timestampTz('imported_at')->nullable();
            $table->jsonb('tax_lines')->nullable();

            $table->string('file_path')->nullable();
            $table->string('file_name')->nullable();
            $table->string('file_mime')->nullable();
            $table->unsignedInteger('file_size')->nullable();
            $table->string('file_sha256', 64)->nullable();

            $table->dropUnique('invoices_tenant_id_number_unique');
            $table->unique(['tenant_id', 'file_sha256']);
        });

        DB::statement('create unique index invoices_own_number_unique on invoices (tenant_id, number) where imported_at is null');
        DB::statement('create unique index invoices_imported_number_unique on invoices (tenant_id, number) where imported_at is not null');
        DB::statement('alter table invoices add constraint invoices_import_complete check (imported_at is null or tax_lines is not null)');
    }

    public function down(): void
    {
        DB::statement('alter table invoices drop constraint invoices_import_complete');
        DB::statement('drop index invoices_imported_number_unique');
        DB::statement('drop index invoices_own_number_unique');

        Schema::table('invoices', function (Blueprint $table) {
            $table->dropUnique(['tenant_id', 'file_sha256']);
            $table->unique(['tenant_id', 'number'], 'invoices_tenant_id_number_unique');
            $table->dropColumn(['imported_at', 'tax_lines', 'file_path', 'file_name', 'file_mime', 'file_size', 'file_sha256']);
        });
    }
};
