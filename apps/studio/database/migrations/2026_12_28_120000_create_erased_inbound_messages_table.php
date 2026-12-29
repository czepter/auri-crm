<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('erased_inbound_messages', function (Blueprint $table) {
            $table->id();
            $table->tenantId();
            $table->string('message_id_hash', 64);
            $table->timestampTz('created_at');

            $table->unique(['tenant_id', 'message_id_hash']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('erased_inbound_messages');
    }
};
