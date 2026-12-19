<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('gallery_former_addresses', function (Blueprint $table) {
            $table->id();
            $table->tenantId();

            $table->foreignId('gallery_id')->constrained()->cascadeOnDelete();
            $table->string('prefix');
            $table->string('slug');
            $table->timestampsTz();

            $table->unique(['tenant_id', 'prefix', 'slug']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('gallery_former_addresses');
    }
};
