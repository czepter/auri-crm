<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('credit_notes', function (Blueprint $table) {
            $table->unsignedInteger('refund_amount')->nullable()->after('amount');
        });

        Schema::table('credit_note_refund_attempts', function (Blueprint $table) {
            $table->unsignedInteger('refund_amount')->nullable()->after('amount');
        });
    }

    public function down(): void
    {
        Schema::table('credit_note_refund_attempts', function (Blueprint $table) {
            $table->dropColumn('refund_amount');
        });

        Schema::table('credit_notes', function (Blueprint $table) {
            $table->dropColumn('refund_amount');
        });
    }
};
