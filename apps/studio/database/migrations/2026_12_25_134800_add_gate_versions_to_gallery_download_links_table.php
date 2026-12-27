<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // Null on links minted before this column: they expire within GalleryDownloadLink::VALID_FOR_DAYS anyway.
    public function up(): void
    {
        Schema::table('gallery_download_links', function (Blueprint $table) {
            $table->unsignedInteger('download_pin_version')->nullable();
            $table->unsignedInteger('view_password_version')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('gallery_download_links', function (Blueprint $table) {
            $table->dropColumn(['download_pin_version', 'view_password_version']);
        });
    }
};
