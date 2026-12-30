<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('credit_notes', function (Blueprint $table) {
            $table->json('credited_item_ids')->nullable()->after('amount');
        });

        Schema::table('credit_note_refund_attempts', function (Blueprint $table) {
            $table->json('credited_item_ids')->nullable()->after('amount');
        });
    }

    public function down(): void
    {
        Schema::table('credit_note_refund_attempts', function (Blueprint $table) {
            $table->dropColumn('credited_item_ids');
        });

        Schema::table('credit_notes', function (Blueprint $table) {
            $table->dropColumn('credited_item_ids');
        });
    }
};
