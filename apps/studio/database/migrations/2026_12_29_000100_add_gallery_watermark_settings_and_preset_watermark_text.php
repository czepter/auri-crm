<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('studio_settings', function (Blueprint $table) {
            $table->string('gallery_watermark_text', 80)->nullable();
            $table->string('gallery_watermark_logo_path')->nullable();
            $table->string('gallery_watermark_position', 16)->default('tiled');
        });

        DB::statement("alter table studio_settings add constraint studio_settings_gallery_watermark_position_check check (gallery_watermark_position in ('bottom_right', 'center', 'tiled'))");

        Schema::table('gallery_presets', function (Blueprint $table) {
            $table->string('watermark_text', 80)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('gallery_presets', function (Blueprint $table) {
            $table->dropColumn('watermark_text');
        });

        DB::statement('alter table studio_settings drop constraint studio_settings_gallery_watermark_position_check');

        Schema::table('studio_settings', function (Blueprint $table) {
            $table->dropColumn([
                'gallery_watermark_text',
                'gallery_watermark_logo_path',
                'gallery_watermark_position',
            ]);
        });
    }
};
