<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('galleries', function (Blueprint $table) {
            $table->date('album_deadline_on')->nullable();
            $table->unsignedInteger('album_extra_price_cents')->nullable();
            $table->unsignedSmallInteger('album_reminder_after_days')->nullable();
            $table->timestampTz('album_reminder_sent_at')->nullable();
        });

        Schema::table('packages', function (Blueprint $table) {
            $table->unsignedInteger('album_extra_price_cents')->nullable();
        });

        Schema::table('gallery_presets', function (Blueprint $table) {
            $table->unsignedInteger('album_extra_price_cents')->nullable();
        });

        Schema::table('gallery_lists', function (Blueprint $table) {
            $table->text('submitted_note')->nullable();
            $table->timestampTz('reopened_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('gallery_lists', fn (Blueprint $table) => $table->dropColumn(['submitted_note', 'reopened_at']));
        Schema::table('gallery_presets', fn (Blueprint $table) => $table->dropColumn('album_extra_price_cents'));
        Schema::table('packages', fn (Blueprint $table) => $table->dropColumn('album_extra_price_cents'));
        Schema::table('galleries', fn (Blueprint $table) => $table->dropColumn([
            'album_deadline_on',
            'album_extra_price_cents',
            'album_reminder_after_days',
            'album_reminder_sent_at',
        ]));
    }
};
