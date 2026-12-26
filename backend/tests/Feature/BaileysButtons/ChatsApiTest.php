<?php

namespace Tests\Feature\BaileysButtons;

use App\Models\User;
use App\Modules\BaileysButtons\Models\BaileysConversation;
use App\Modules\BaileysButtons\Models\BaileysMessage;
use App\Modules\BaileysButtons\Models\BaileysNumber;
use App\Modules\BaileysButtons\Services\ChatLog;

class ChatsApiTest extends BaileysTestCase
{
    private $company;
    private $a;
    private $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = $this->makeCompany(['baileys_session_id' => null]);
        $this->a = BaileysNumber::create(['company_id' => $this->company->id, 'label' => 'Sales', 'phone' => '911', 'session_id' => 's1']);
        $this->b = BaileysNumber::create(['company_id' => $this->company->id, 'label' => 'Support', 'phone' => '922', 'session_id' => 's2']);
        $this->withoutMiddleware();
        $u = new User(); $u->forceFill(['id' => 7, 'company_id' => $this->company->id]); $this->actingAs($u);
    }

    private function in(?int $numberId, string $phone, string $text, string $id, ?string $name = null, ?int $companyId = null): void
    {
        app(ChatLog::class)->inbound($companyId ?? $this->company->id, $numberId, "{$phone}@s.whatsapp.net", $text, 'text', $id, $name);
    }

    public function test_list_is_newest_first_company_scoped_and_labelled_with_its_number(): void
    {
        $this->in($this->a->id, '919000000001', 'first', 'W1', 'Asha');
        $this->travel(1)->minutes();
        $this->in($this->b->id, '919000000002', 'second', 'W2');
        $other = $this->makeCompany(['baileys_session_id' => null]);
        $this->in(null, '919000000003', 'someone else', 'W3', null, $other->id);

        $r = $this->getJson('/api/v1/baileys/chats')->assertOk();
        $rows = $r->json('data');
        $this->assertSame(['919000000002', '919000000001'], array_column($rows, 'phone'));
        $this->assertSame(['Support', 'Sales'], array_column($rows, 'number_label'));
        $this->assertSame(['Asha', 'second', 1], [$rows[1]['contact_name'], $rows[0]['last_message_preview'], $rows[0]['unread_count']]);
        $this->assertSame(2, $r->json('unread_total'));
    }

    public function test_list_filters_by_number_and_searches_phone_and_name(): void
    {
        $this->in($this->a->id, '919000000001', 'hi', 'W1', 'Asha');
        $this->in($this->b->id, '919000000002', 'hi', 'W2', 'Ravi');
        $phones = fn ($q) => array_column($this->getJson('/api/v1/baileys/chats' . $q)->json('data'), 'phone');

        $this->assertSame(['919000000002'], $phones('?number_id=' . $this->b->id));
        $this->assertSame(['919000000001'], $phones('?search=Asha'));
        $this->assertSame(['919000000002'], $phones('?search=0002'));
        $this->assertSame([], $phones('?search=nobody'));
    }

    public function test_messages_come_oldest_first_and_page_backwards(): void
    {
        $this->in($this->a->id, '919000000001', 'm0', 'W0');
        $conv = BaileysConversation::first();
        for ($i = 1; $i < 60; $i++) { $this->in($this->a->id, '919000000001', "m$i", "W$i"); }

        $first = $this->getJson("/api/v1/baileys/chats/{$conv->id}/messages")->assertOk();
        $msgs = $first->json('messages');
        $this->assertCount(50, $msgs);
        $this->assertSame(['m10', 'm59'], [$msgs[0]['content'], $msgs[49]['content']]);
        $this->assertTrue($first->json('has_more'));

        $older = $this->getJson("/api/v1/baileys/chats/{$conv->id}/messages?before={$msgs[0]['id']}")->json();
        $this->assertSame(['m0', 'm9'], [$older['messages'][0]['content'], $older['messages'][9]['content']]);
        $this->assertFalse($older['has_more']);
    }

    public function test_opening_a_chat_marks_it_read(): void
    {
        $this->in($this->a->id, '919000000001', 'hi', 'W1');
        $conv = BaileysConversation::first();
        $this->postJson("/api/v1/baileys/chats/{$conv->id}/read")->assertOk();
        $this->assertSame(0, $conv->fresh()->unread_count);
        $this->assertSame(0, $this->getJson('/api/v1/baileys/chats')->json('unread_total'));
    }

    public function test_another_companys_chat_is_not_reachable(): void
    {
        $other = $this->makeCompany(['baileys_session_id' => null]);
        $this->in(null, '919000000009', 'secret', 'W1', null, $other->id);
        $id = BaileysConversation::where('company_id', $other->id)->value('id');
        $this->getJson("/api/v1/baileys/chats/$id/messages")->assertNotFound();
        $this->postJson("/api/v1/baileys/chats/$id/read")->assertNotFound();
        $this->assertSame(1, BaileysConversation::find($id)->unread_count);
    }
}
