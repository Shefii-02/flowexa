<?php

namespace Tests\Feature\BaileysButtons;

use App\Modules\BaileysButtons\Models\BaileysConversation;
use App\Modules\BaileysButtons\Models\BaileysMessage;
use App\Modules\BaileysButtons\Services\ChatLog;
use Illuminate\Support\Facades\Schema;

class ChatLogTest extends BaileysTestCase
{
    private const CHAT = '919876543210@s.whatsapp.net';

    private function log(): ChatLog { return app(ChatLog::class); }

    public function test_tables_exist(): void
    {
        $this->assertTrue(Schema::hasTable('baileys_conversations'));
        $this->assertTrue(Schema::hasTable('baileys_messages'));
    }

    public function test_an_inbound_message_creates_the_conversation_and_counts_as_unread(): void
    {
        $this->log()->inbound(1, 5, self::CHAT, 'hello', 'text', 'W1', 'Asha');

        $c = BaileysConversation::first();
        $this->assertSame([1, 5, self::CHAT, '919876543210', 'Asha', 'hello', 1], [$c->company_id, $c->number_id, $c->chat_id, $c->phone, $c->contact_name, $c->last_message_preview, $c->unread_count]);
        $m = BaileysMessage::first();
        $this->assertSame(['in', 'customer', 'text', 'hello', 'W1', 'received'], [$m->direction, $m->sender, $m->type, $m->content, $m->wa_message_id, $m->status]);
        $this->assertNotNull($c->last_message_at);
    }

    public function test_more_messages_join_the_same_conversation_and_the_same_message_id_is_stored_once(): void
    {
        $this->log()->inbound(1, 5, self::CHAT, 'one', 'text', 'W1', null);
        $this->log()->inbound(1, 5, self::CHAT, 'two', 'text', 'W2', 'Asha');
        $this->log()->inbound(1, 5, self::CHAT, 'two again', 'text', 'W2', 'Asha');   // the gateway retried

        $this->assertSame(1, BaileysConversation::count());
        $this->assertSame(2, BaileysMessage::count());
        $c = BaileysConversation::first();
        $this->assertSame([2, 'Asha', 'two'], [$c->unread_count, $c->contact_name, $c->last_message_preview]);
    }

    public function test_the_same_customer_on_two_numbers_is_two_conversations(): void
    {
        $this->log()->inbound(1, 5, self::CHAT, 'hi', 'text', 'W1');
        $this->log()->inbound(1, 6, self::CHAT, 'hi', 'text', 'W1');   // same WhatsApp message id on another number is a different message
        $this->assertSame(2, BaileysConversation::count());
        $this->assertSame(2, BaileysMessage::count());
    }

    public function test_group_chats_are_not_stored(): void
    {
        $this->log()->inbound(1, 5, '123-456@g.us', 'hi', 'text', 'W1');
        $this->assertSame(0, BaileysConversation::count());
    }

    public function test_an_outbound_text_is_a_bot_message_and_does_not_add_unread(): void
    {
        $this->log()->inbound(1, 5, self::CHAT, 'hi', 'text', 'W1');
        $this->log()->outbound(1, 5, self::CHAT, ['type' => 'text', 'text' => ['body' => 'Welcome!']], true, null, 'OUT1');

        $m = BaileysMessage::where('direction', 'out')->first();
        $this->assertSame(['bot', 'text', 'Welcome!', 'sent', 'OUT1'], [$m->sender, $m->type, $m->content, $m->status, $m->wa_message_id]);
        $c = BaileysConversation::first();
        $this->assertSame([1, 'Welcome!'], [$c->unread_count, $c->last_message_preview]);
    }

    public function test_buttons_and_media_are_written_out_readably(): void
    {
        $this->log()->outbound(1, 5, self::CHAT, ['type' => 'interactive', 'interactive' => ['type' => 'button', 'body' => ['text' => 'When?'], 'action' => ['buttons' => [
            ['type' => 'reply', 'reply' => ['id' => 'a', 'title' => 'Today']], ['type' => 'reply', 'reply' => ['id' => 'b', 'title' => 'Tomorrow']]]]]], true);
        $this->log()->outbound(1, 5, self::CHAT, ['kind' => 'media', 'type' => 'image', 'url' => 'https://x/a.png', 'caption' => 'Look'], true);

        $this->assertSame(["When?\n• Today\n• Tomorrow", "🖼️ image: https://x/a.png\nLook"], BaileysMessage::orderBy('id')->pluck('content')->all());
    }

    public function test_a_failed_send_is_kept_with_its_reason(): void
    {
        $this->log()->outbound(1, 5, self::CHAT, ['type' => 'text', 'text' => ['body' => 'Hello']], false, 'session not open');
        $m = BaileysMessage::first();
        $this->assertSame(['failed', 'session not open'], [$m->status, $m->failure]);
    }

    public function test_a_legacy_message_without_a_number_still_works(): void
    {
        $this->log()->inbound(1, null, self::CHAT, 'hi', 'text', 'W1');
        $this->log()->inbound(1, null, self::CHAT, 'again', 'text', 'W2');
        $this->assertSame([1, 2], [BaileysConversation::count(), (int) BaileysConversation::value('unread_count')]);
    }

    public function test_logging_never_throws_even_when_the_tables_are_gone(): void
    {
        Schema::drop('baileys_messages');
        $this->log()->inbound(1, 5, self::CHAT, 'hi', 'text', 'W1');
        $this->log()->outbound(1, 5, self::CHAT, ['type' => 'text', 'text' => ['body' => 'x']], true);
        $this->assertTrue(true);   // reaching here is the assertion: a log failure must never break messaging
    }

    public function test_only_one_to_one_chats_are_stored(): void
    {
        foreach (['status@broadcast', '1203630@newsletter', '99999@broadcast', '123-456@g.us'] as $jid) {
            $this->log()->inbound(1, 5, $jid, 'caption', 'text', 'W-' . $jid);
            $this->log()->outbound(1, 5, $jid, ['type' => 'text', 'text' => ['body' => 'x']], true);
        }
        $this->assertSame(0, BaileysConversation::count());
        $this->log()->inbound(1, 5, '1234567@lid', 'hi', 'text', 'W1');
        $this->assertSame(1, BaileysConversation::count());
    }

    public function test_very_long_content_and_phone_are_cut_so_the_row_is_not_lost(): void
    {
        $this->log()->inbound(1, 5, str_repeat('9', 90) . '@lid', str_repeat('é', 9000), 'text', 'W1');
        $this->assertSame(4000, mb_strlen(BaileysMessage::first()->content));
        $this->assertLessThanOrEqual(40, strlen(BaileysConversation::first()->phone));
    }

    public function test_the_database_itself_refuses_a_second_copy_of_an_inbound_message(): void
    {
        $this->log()->inbound(1, 5, self::CHAT, 'hi', 'text', 'W1');
        $conv = BaileysConversation::first();
        $this->expectException(\Illuminate\Database\QueryException::class);
        BaileysMessage::create(['conversation_id' => $conv->id, 'company_id' => 1, 'number_id' => 5, 'direction' => 'in', 'sender' => 'customer', 'content' => 'again', 'inbound_key' => 'W1']);
    }

    public function test_outbound_messages_sharing_an_id_are_all_kept(): void
    {
        foreach (['a', 'b'] as $t) { $this->log()->outbound(1, 5, self::CHAT, ['type' => 'text', 'text' => ['body' => $t]], true, null, 'SAME'); }
        $this->assertSame(2, BaileysMessage::where('direction', 'out')->count());
    }
}
