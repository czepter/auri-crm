<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A quote a previous system issued is a row of its own kind: imported_at
 * marks it, tax_lines freezes its VAT, the file columns hold the uploaded
 * original. It has no share token. Own numbers come from the counter and
 * keep no index; imported numbers are unique among imports only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('quotes', function (Blueprint $table) {
            $table->timestampTz('imported_at')->nullable();
            $table->jsonb('tax_lines')->nullable();

            $table->string('file_path')->nullable();
            $table->string('file_name')->nullable();
            $table->string('file_mime')->nullable();
            $table->unsignedInteger('file_size')->nullable();
            $table->string('file_sha256', 64)->nullable();

            $table->unique(['tenant_id', 'file_sha256']);
        });

        DB::statement('create unique index quotes_imported_number_unique on quotes (tenant_id, number) where imported_at is not null');
        DB::statement("alter table quotes add constraint quotes_import_complete check (imported_at is null or (tax_lines is not null and number is not null and share_token is null and status in ('sent', 'accepted', 'expired', 'superseded')))");
    }

    public function down(): void
    {
        DB::statement('alter table quotes drop constraint quotes_import_complete');
        DB::statement('drop index quotes_imported_number_unique');

        Schema::table('quotes', function (Blueprint $table) {
            $table->dropUnique(['tenant_id', 'file_sha256']);
            $table->dropColumn(['imported_at', 'tax_lines', 'file_path', 'file_name', 'file_mime', 'file_size', 'file_sha256']);
        });
    }
};
