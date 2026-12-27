<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('quote_acceptances', function (Blueprint $table) {
            $table->id();
            $table->tenantId();

            $table->foreignId('quote_id')->constrained()->cascadeOnDelete();
            $table->foreignId('contact_id')->nullable()->constrained()->nullOnDelete();

            $table->timestampTz('accepted_at');
            $table->string('ip', 45)->nullable();
            $table->string('user_agent', 512)->nullable();
            $table->string('signature_name')->nullable();

            // Frozen: the quote's number and version as they were signed, not as a later edit leaves them.
            $table->string('quote_number');
            $table->unsignedSmallInteger('revision');

            // deep_link | sign_in | share_link | staff | api
            $table->string('via', 16);

            $table->timestampsTz();

            $table->index('quote_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('quote_acceptances');
    }
};
