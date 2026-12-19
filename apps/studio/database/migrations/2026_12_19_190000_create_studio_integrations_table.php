<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * AURIC-172: per-studio provider credentials. Secrets are AES-256-GCM under
 * the installation KEK, bound to tenant_id + kind; only last4 is readable.
 * Ciphertext and nonce are stored base64 in text, which pdo_pgsql binds
 * safely, unlike raw bytes into bytea.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('studio_integrations', function (Blueprint $table) {
            $table->id();
            $table->tenantId();
            $table->string('kind');
            $table->boolean('enabled')->default(false);
            $table->jsonb('config')->default('{}');
            $table->text('secret_ciphertext')->nullable();
            $table->string('secret_nonce')->nullable();
            $table->unsignedSmallInteger('secret_key_version')->nullable();
            $table->string('secret_last4', 4)->nullable();
            $table->string('status')->default('off');
            $table->timestampTz('status_checked_at')->nullable();
            $table->string('status_error_code')->nullable();
            $table->string('status_error')->nullable();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'kind']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('studio_integrations');
    }
};
