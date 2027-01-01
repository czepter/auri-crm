<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('studio_settings', fn (Blueprint $table) => $table->text('zero_rate_note')->nullable());
        Schema::table('invoices', fn (Blueprint $table) => $table->text('zero_rate_note')->nullable());
    }

    public function down(): void
    {
        Schema::table('studio_settings', fn (Blueprint $table) => $table->dropColumn('zero_rate_note'));
        Schema::table('invoices', fn (Blueprint $table) => $table->dropColumn('zero_rate_note'));
    }
};
