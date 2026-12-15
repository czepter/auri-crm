<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('automation_rules', function (Blueprint $table) {
            $table->boolean('is_active')->default(false)->change();
            $table->timestampTz('previewed_at')->nullable();
            $table->foreignId('previewed_by_id')->nullable()->constrained('users')->nullOnDelete();
        });

        // A studio's running automation must not stop on deploy.
        DB::table('automation_rules')->where('is_active', true)->update(['previewed_at' => now()]);
    }

    public function down(): void
    {
        Schema::table('automation_rules', function (Blueprint $table) {
            $table->boolean('is_active')->default(true)->change();
            $table->dropConstrainedForeignId('previewed_by_id');
            $table->dropColumn('previewed_at');
        });
    }
};
