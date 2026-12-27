<?php

use App\Automation\Actions\SeedWorkflowTemplates;
use App\Models\StudioSettings;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * AURIC-203: a voucher is sold as its own case, so the workflow engine,
 * which runs on cases, reaches it like any other. Vorlage 13 Gutscheine is
 * seeded switched off; templates a studio already has stay as they are.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vouchers', function (Blueprint $table) {
            $table->id();
            $table->tenantId();
            $table->publicId();
            $table->foreignId('case_id')->constrained('cases')->cascadeOnDelete();
            $table->string('code');
            $table->unsignedInteger('value_cents');
            $table->foreignId('buyer_contact_id')->nullable()->constrained('contacts')->nullOnDelete();
            $table->foreignId('recipient_contact_id')->nullable()->constrained('contacts')->nullOnDelete();
            $table->date('issued_on');
            $table->date('expires_on');
            $table->timestampTz('redeemed_at')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'case_id']);
            $table->unique(['tenant_id', 'code']);
        });

        if (StudioSettings::query()->whereNotNull('onboarding_completed_at')->exists()) {
            app(SeedWorkflowTemplates::class)();
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('vouchers');
    }
};
