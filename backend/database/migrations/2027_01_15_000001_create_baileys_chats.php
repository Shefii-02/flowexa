<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Flow Chat Button → Chats: every customer message on a Baileys number, and every message a flow / survey sends back. */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('baileys_conversations', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id')->index();
            $t->unsignedBigInteger('number_id')->nullable();
            $t->string('chat_id', 100);
            $t->string('phone', 40)->nullable();
            $t->string('contact_name', 150)->nullable();
            $t->timestamp('last_message_at')->nullable()->index();
            $t->string('last_message_preview', 200)->nullable();
            $t->unsignedInteger('unread_count')->default(0);
            $t->timestamps();
            $t->unique(['number_id', 'chat_id']);
        });

        Schema::create('baileys_messages', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('conversation_id');
            $t->unsignedBigInteger('company_id')->index();
            $t->unsignedBigInteger('number_id')->nullable();
            $t->string('direction', 3);                          // in | out
            $t->string('sender', 20);                            // customer | bot
            $t->string('type', 20)->default('text');             // text | reply | interactive | media
            $t->mediumText('content')->nullable();
            $t->string('wa_message_id', 100)->nullable();
            $t->string('inbound_key', 100)->nullable();            // = wa_message_id for customer messages only, so the unique index below de-duplicates them
            $t->string('status', 20)->default('received');       // received | sent | failed
            $t->string('failure', 500)->nullable();
            $t->timestamp('created_at')->useCurrent();
            $t->index(['conversation_id', 'id']);
            $t->unique(['number_id', 'inbound_key']);             // the gateway may deliver a customer message twice (outbound rows have no key, so they never clash)
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('baileys_messages');
        Schema::dropIfExists('baileys_conversations');
    }
};
