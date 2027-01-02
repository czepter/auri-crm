<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('gallery_email_verifications', function (Blueprint $table) {
            $table->string('pending_name', 120)->nullable()->after('email');
        });
    }

    public function down(): void
    {
        Schema::table('gallery_email_verifications', function (Blueprint $table) {
            $table->dropColumn('pending_name');
        });
    }
};
