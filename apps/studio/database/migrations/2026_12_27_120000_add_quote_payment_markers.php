<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('quotes', function (Blueprint $table) {
            $table->timestamp('payments_waived_at')->nullable();
        });
        // was_final stays null on every invoice already issued.
        Schema::table('invoices', function (Blueprint $table) {
            $table->boolean('was_final')->nullable();
            $table->integer('confirmed_deviation')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('quotes', function (Blueprint $table) {
            $table->dropColumn('payments_waived_at');
        });
        Schema::table('invoices', function (Blueprint $table) {
            $table->dropColumn(['was_final', 'confirmed_deviation']);
        });
    }
};
