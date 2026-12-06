<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Klein (12 px) oder normal (16 px) als Grundschrift. Eine Spalte am
     * Nutzer statt eines Cookies, aus demselben Grund wie `lead_view`: die
     * Wahl gilt auch am zweiten Rechner.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('text_size')->default('normal');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('text_size');
        });
    }
};
