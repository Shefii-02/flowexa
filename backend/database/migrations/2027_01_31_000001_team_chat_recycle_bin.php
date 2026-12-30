<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Deleting a chat or group is recoverable for 30 days, then the daily `team-chat:purge-deleted` removes it for good.
 *  · team_chats: deleted for EVERYONE — kept (messages, files) but hidden, with who did it and whether its files go too when it is finally purged
 *  · team_chat_members: deleted / cleared for ME — remembers when, and what my "cleared before" mark was, so Restore brings the messages back
 * Run this BEFORE deploying the chat server: it reads the same tables.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('team_chats', function (Blueprint $t) {
            $t->timestamp('deleted_at')->nullable()->index();
            $t->unsignedBigInteger('deleted_by')->nullable();
            $t->boolean('purge_media')->default(true);
        });
        Schema::table('team_chat_members', function (Blueprint $t) {
            $t->timestamp('hidden_at')->nullable();
            $t->unsignedBigInteger('cleared_prev_id')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('team_chat_members', fn (Blueprint $t) => $t->dropColumn(['hidden_at', 'cleared_prev_id']));
        Schema::table('team_chats', function (Blueprint $t) { $t->dropIndex(['deleted_at']); $t->dropColumn(['deleted_at', 'deleted_by', 'purge_media']); });
    }
};
