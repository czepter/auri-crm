<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * AURIC-134: the album selection a couple sends to the studio.
     *
     * The status is read from the two timestamps (draft, sent, accepted), so
     * there is no third column that could disagree with them. album_limit is
     * copied from the package when the gallery is born and is never linked
     * back to it.
     *
     * No unique index on the album per client: MergeContacts moves
     * gallery_lists.contact_id as a plain update, and two merged contacts
     * with an album each must not make that fail. albumFor() is the one
     * writer, the same way unnamedFor() is for the heart.
     */
    public function up(): void
    {
        Schema::table('gallery_lists', function (Blueprint $table) {
            $table->boolean('is_album')->default(false);
            $table->timestampTz('sent_at')->nullable();
            $table->foreignId('sent_by_contact_id')->nullable()->constrained('contacts')->nullOnDelete();
            $table->timestampTz('accepted_at')->nullable();
            $table->foreignId('accepted_by_user_id')->nullable()->constrained('users')->nullOnDelete();
        });

        Schema::table('galleries', function (Blueprint $table) {
            $table->unsignedSmallInteger('album_limit')->nullable();
        });

        Schema::table('packages', function (Blueprint $table) {
            $table->unsignedSmallInteger('album_limit')->nullable();
        });

        Schema::table('tasks', function (Blueprint $table) {
            $table->foreignId('gallery_list_id')->nullable()->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('tasks', fn (Blueprint $table) => $table->dropConstrainedForeignId('gallery_list_id'));
        Schema::table('packages', fn (Blueprint $table) => $table->dropColumn('album_limit'));
        Schema::table('galleries', fn (Blueprint $table) => $table->dropColumn('album_limit'));
        Schema::table('gallery_lists', function (Blueprint $table) {
            $table->dropConstrainedForeignId('accepted_by_user_id');
            $table->dropColumn('accepted_at');
            $table->dropConstrainedForeignId('sent_by_contact_id');
            $table->dropColumn(['sent_at', 'is_album']);
        });
    }
};
