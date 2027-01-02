<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('asset_comments', function (Blueprint $table) {
            $table->string('author_name', 120)->nullable()->after('guest_identifier');
        });

        Schema::table('gallery_guests', function (Blueprint $table) {
            $table->string('name')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('asset_comments', function (Blueprint $table) {
            $table->dropColumn('author_name');
        });

        DB::table('gallery_guests')->whereNull('name')->update(['name' => '']);

        Schema::table('gallery_guests', function (Blueprint $table) {
            $table->string('name')->nullable(false)->change();
        });
    }
};
