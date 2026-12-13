<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A credit note a previous system issued is marked by imported_at and holds
 * the uploaded original. Old and new number ranges may overlap, so the unique
 * index on (tenant_id, number) splits in two.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('credit_notes', function (Blueprint $table) {
            $table->timestampTz('imported_at')->nullable();

            $table->string('file_path')->nullable();
            $table->string('file_name')->nullable();
            $table->string('file_mime')->nullable();
            $table->unsignedInteger('file_size')->nullable();
            $table->string('file_sha256', 64)->nullable();

            $table->dropUnique('credit_notes_tenant_id_number_unique');
            $table->unique(['tenant_id', 'file_sha256'], 'credit_notes_tenant_file_unique');
        });

        DB::statement('create unique index credit_notes_own_number_unique on credit_notes (tenant_id, number) where imported_at is null');
        DB::statement('create unique index credit_notes_imported_number_unique on credit_notes (tenant_id, number) where imported_at is not null');
    }

    public function down(): void
    {
        DB::statement('drop index credit_notes_imported_number_unique');
        DB::statement('drop index credit_notes_own_number_unique');

        Schema::table('credit_notes', function (Blueprint $table) {
            $table->dropUnique('credit_notes_tenant_file_unique');
            $table->unique(['tenant_id', 'number'], 'credit_notes_tenant_id_number_unique');
            $table->dropColumn(['imported_at', 'file_path', 'file_name', 'file_mime', 'file_size', 'file_sha256']);
        });
    }
};
