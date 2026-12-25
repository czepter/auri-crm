<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * AURIC-344: an address that carried an erased name is kept only as an HMAC,
 * so a link already sent still finds its gallery. Existing rows stay as they
 * are; only an erasure writes the new shape.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('gallery_former_addresses', function (Blueprint $table) {
            $table->string('prefix')->nullable()->change();
            $table->string('slug')->nullable()->change();
            $table->string('address_hash', 64)->nullable();

            $table->unique(['tenant_id', 'address_hash']);
        });
    }

    public function down(): void
    {
        Schema::table('gallery_former_addresses', function (Blueprint $table) {
            $table->dropUnique(['tenant_id', 'address_hash']);
            $table->dropColumn('address_hash');
        });
    }
};
