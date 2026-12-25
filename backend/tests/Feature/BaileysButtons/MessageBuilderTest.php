<?php

namespace Tests\Feature\BaileysButtons;

use App\Modules\BaileysButtons\Models\BaileysNode;
use App\Modules\BaileysButtons\Services\BaileysMessageBuilder;
use Illuminate\Support\Collection;
use PHPUnit\Framework\TestCase;

class MessageBuilderTest extends TestCase
{
    private function node(array $a): BaileysNode { return (new BaileysNode())->forceFill($a); }
    private function kids(int $n, string $prefix = 'Opt'): Collection
    {
        return collect(range(1, $n))->map(fn ($i) => $this->node(['id' => $i, 'title' => "$prefix $i", 'reply_id' => "r$i"]));
    }
    private function build(BaileysNode $n, Collection $kids): array { return (new BaileysMessageBuilder())->build($n, $kids, '919876543210'); }

    public function test_button_node_makes_reply_buttons_with_child_reply_ids(): void
    {
        $out = $this->build($this->node(['type' => 'button', 'message' => 'When?']), $this->kids(2));
        $this->assertCount(1, $out);
        $this->assertSame('interactive', $out[0]['type']);
        $this->assertSame('919876543210', $out[0]['to']);
        $this->assertSame('button', $out[0]['interactive']['type']);
        $this->assertSame('When?', $out[0]['interactive']['body']['text']);
        $this->assertSame(
            [['type' => 'reply', 'reply' => ['id' => 'r1', 'title' => 'Opt 1']], ['type' => 'reply', 'reply' => ['id' => 'r2', 'title' => 'Opt 2']]],
            $out[0]['interactive']['action']['buttons']
        );
    }

    public function test_button_titles_truncated_to_20(): void
    {
        $out = $this->build($this->node(['type' => 'button', 'message' => 'x']), collect([$this->node(['title' => str_repeat('a', 30), 'reply_id' => 'r1'])]));
        $this->assertSame(20, mb_strlen($out[0]['interactive']['action']['buttons'][0]['reply']['title']));
    }

    public function test_list_node_makes_rows_up_to_10(): void
    {
        $out = $this->build($this->node(['type' => 'list', 'message' => 'Pick']), $this->kids(12, str_repeat('b', 30)));
        $rows = $out[0]['interactive']['action']['sections'][0]['rows'];
        $this->assertSame('list', $out[0]['interactive']['type']);
        $this->assertCount(10, $rows);
        $this->assertSame(['id' => 'r1', 'title' => str_repeat('b', 24)], $rows[0]);
        $this->assertSame('Options', $out[0]['interactive']['action']['button']);
    }

    public function test_text_and_capture_nodes_are_plain_text(): void
    {
        foreach (['text', 'capture'] as $type) {
            $this->assertSame(
                [['messaging_product' => 'whatsapp', 'to' => '919876543210', 'type' => 'text', 'text' => ['body' => 'Hello']]],
                $this->build($this->node(['type' => $type, 'message' => 'Hello']), collect())
            );
        }
    }

    public function test_media_node_returns_media_descriptor(): void
    {
        $out = $this->build($this->node(['type' => 'media', 'media_type' => 'image', 'media_url' => 'https://x/y.png', 'message' => 'Look']), collect());
        $this->assertSame([['kind' => 'media', 'to' => '919876543210', 'type' => 'image', 'url' => 'https://x/y.png', 'caption' => 'Look']], $out);
    }

    public function test_empty_message_falls_back_to_please_choose_an_option(): void
    {
        $out = $this->build($this->node(['type' => 'button', 'message' => '  ']), $this->kids(1));
        $this->assertSame('Please choose an option:', $out[0]['interactive']['body']['text']);
    }

    public function test_button_with_no_children_sends_nothing_and_delay_sends_nothing(): void
    {
        $this->assertSame([], $this->build($this->node(['type' => 'button', 'message' => 'x']), collect()));
        $this->assertSame([], $this->build($this->node(['type' => 'delay', 'delay_seconds' => 5]), collect()));
    }

    public function test_text_node_without_a_message_sends_nothing(): void
    {
        $this->assertSame([], $this->build($this->node(['type' => 'text', 'message' => '  ']), collect()));
    }
}
