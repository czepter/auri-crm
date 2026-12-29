<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            $table->jsonb('send_tokens')->nullable();
        });

        Schema::create('message_deliveries', function (Blueprint $table) {
            $table->id();
            $table->tenantId();
            $table->foreignId('message_id')->constrained('messages')->cascadeOnDelete();
            $table->foreignId('contact_id')->constrained('contacts')->cascadeOnDelete();
            $table->timestampTz('delivered_at');
            $table->timestampTz('created_at')->useCurrent();

            $table->unique(['message_id', 'contact_id']);
            $table->index(['tenant_id', 'contact_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('message_deliveries');

        Schema::table('messages', function (Blueprint $table) {
            $table->dropColumn('send_tokens');
        });
    }
};
