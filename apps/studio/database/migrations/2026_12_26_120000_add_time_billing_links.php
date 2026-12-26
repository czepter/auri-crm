<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoice_items', function (Blueprint $table) {
            $table->foreignId('time_quote_id')->nullable()->constrained('quotes')->nullOnDelete();
        });
        Schema::table('payment_installments', function (Blueprint $table) {
            $table->foreignId('quote_id')->nullable()->constrained('quotes')->nullOnDelete();
        });
        // False on every existing row: a quote already sent keeps the VAT the client read.
        Schema::table('quotes', function (Blueprint $table) {
            $table->boolean('vat_covers_time')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('invoice_items', function (Blueprint $table) {
            $table->dropConstrainedForeignId('time_quote_id');
        });
        Schema::table('payment_installments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('quote_id');
        });
        Schema::table('quotes', function (Blueprint $table) {
            $table->dropColumn('vat_covers_time');
        });
    }
};
