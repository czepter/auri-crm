<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('client_deep_links', function (Blueprint $table) {
            $table->id();
            $table->tenantId();
            $table->publicId();

            $table->foreignId('contact_id')->constrained()->cascadeOnDelete();
            $table->foreignId('case_id')->constrained('cases')->cascadeOnDelete();

            $table->string('target', 32);
            $table->string('target_id', 24)->nullable();

            $table->string('token_hash', 64)->unique();

            // Of the address the mail went to. A changed address no longer
            // matches, so every link sent to the old one dies without a rewrite.
            $table->string('email_hash', 64);

            $table->timestampTz('expires_at');
            $table->timestampTz('revoked_at')->nullable();
            $table->timestampTz('last_used_at')->nullable();

            $table->timestampsTz();

            $table->index('contact_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('client_deep_links');
    }
};
