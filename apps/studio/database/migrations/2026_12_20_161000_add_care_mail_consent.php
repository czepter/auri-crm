<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** AURIC-149: the legal basis of care mails per studio, and every consent or objection per contact. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('studio_settings', function (Blueprint $table) {
            $table->string('care_mail_basis')->default('opt_in');
            $table->text('care_mail_notice')->nullable();
        });

        DB::statement("ALTER TABLE studio_settings ADD CONSTRAINT studio_settings_care_mail_basis_check CHECK (care_mail_basis IN ('opt_out', 'opt_in'))");

        // Append-only: the latest row per purpose is the answer, the older ones are the proof.
        Schema::create('contact_consents', function (Blueprint $table) {
            $table->id();
            $table->tenantId();
            $table->foreignId('contact_id')->constrained()->cascadeOnDelete();
            $table->string('purpose');
            $table->string('status');
            $table->string('source');
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('recorded_at');

            $table->index(['tenant_id', 'contact_id', 'purpose', 'recorded_at']);
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE contact_consents ADD CONSTRAINT contact_consents_purpose_check CHECK (purpose IN ('care', 'sales'));
            ALTER TABLE contact_consents ADD CONSTRAINT contact_consents_status_check CHECK (status IN ('granted', 'objected'));
            ALTER TABLE contact_consents ADD CONSTRAINT contact_consents_source_check CHECK (source IN ('inquiry_form', 'studio', 'unsubscribe_link'));
        SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('contact_consents');
        DB::statement('ALTER TABLE studio_settings DROP CONSTRAINT studio_settings_care_mail_basis_check');

        Schema::table('studio_settings', function (Blueprint $table) {
            $table->dropColumn(['care_mail_basis', 'care_mail_notice']);
        });
    }
};
