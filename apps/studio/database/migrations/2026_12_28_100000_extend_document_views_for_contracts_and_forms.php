<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('document_views', function (Blueprint $table) {
            $table->foreignId('contract_id')->nullable()->after('invoice_id')->constrained()->cascadeOnDelete();
            $table->foreignId('form_instance_id')->nullable()->after('contract_id')->constrained()->cascadeOnDelete();

            $table->index('contract_id');
            $table->index('form_instance_id');
        });

        DB::statement('ALTER TABLE document_views DROP CONSTRAINT document_views_one_document');
        DB::statement('ALTER TABLE document_views ADD CONSTRAINT document_views_one_document CHECK (num_nonnulls(quote_id, invoice_id, contract_id, form_instance_id) = 1)');
    }

    public function down(): void
    {
        DB::table('document_views')
            ->whereNotNull('contract_id')
            ->orWhereNotNull('form_instance_id')
            ->delete();

        DB::statement('ALTER TABLE document_views DROP CONSTRAINT document_views_one_document');
        DB::statement('ALTER TABLE document_views ADD CONSTRAINT document_views_one_document CHECK ((quote_id IS NULL) <> (invoice_id IS NULL))');

        Schema::table('document_views', function (Blueprint $table) {
            $table->dropConstrainedForeignId('form_instance_id');
            $table->dropConstrainedForeignId('contract_id');
        });
    }
};
