<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('private_assets', function (Blueprint $table) {
            $table->id();
            $table->tenantId();
            $table->publicId();

            $table->foreignId('gallery_id')->constrained()->cascadeOnDelete();
            $table->string('asset_key');
            $table->string('set_by');
            $table->foreignId('contact_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('staff_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'gallery_id', 'asset_key'], 'private_assets_unique_key');
        });

        DB::statement("alter table private_assets add constraint private_assets_set_by_check check (set_by in ('client', 'studio'))");

        // Ein Gast-Archiv kann ein Bild enthalten, das inzwischen privat ist.
        Schema::table('zip_builds', function (Blueprint $table) {
            $table->string('attempt')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('zip_builds', fn (Blueprint $table) => $table->dropColumn('attempt'));
        Schema::dropIfExists('private_assets');
    }
};
