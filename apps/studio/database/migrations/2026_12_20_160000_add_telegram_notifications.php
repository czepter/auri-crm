<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * AURIC-145: Telegram as one more channel of the existing notifications.
 * The link token is stored as a sha256 and lives ten minutes. Per-event
 * switches are null until the owner touches them; the defaults live in
 * App\Notifications\Enums\TelegramEvent.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->bigInteger('telegram_chat_id')->nullable();
            $table->string('telegram_username')->nullable();
            $table->string('telegram_link_token', 64)->nullable()->index();
            $table->timestampTz('telegram_link_expires_at')->nullable();
        });

        Schema::table('studio_settings', function (Blueprint $table) {
            $table->jsonb('telegram_events')->nullable();
        });

        Schema::create('telegram_pending', function (Blueprint $table) {
            $table->id();
            $table->tenantId();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('event');
            $table->string('title');
            $table->string('line')->nullable();
            $table->string('url');
            $table->unsignedSmallInteger('count')->default(1);
            $table->timestampTz('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('telegram_pending');

        Schema::table('studio_settings', function (Blueprint $table) {
            $table->dropColumn('telegram_events');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['telegram_chat_id', 'telegram_username', 'telegram_link_token', 'telegram_link_expires_at']);
        });
    }
};
