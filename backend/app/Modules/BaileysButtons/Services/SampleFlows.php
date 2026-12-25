<?php

namespace App\Modules\BaileysButtons\Services;

use App\Modules\BaileysButtons\Models\BaileysFlow;
use App\Modules\BaileysButtons\Models\BaileysNode;

/** The ready-made flows behind the "Create sample flows" button: drafts a user can open, edit and activate. */
class SampleFlows
{
    public function __construct(private ActivityLogger $log) {}

    /** @return list<BaileysFlow> the flows created now (samples that already exist on this number are skipped) */
    public function create(int $companyId, int $numberId, ?int $userId = null): array
    {
        $made = [];
        foreach ($this->samples() as $sample) {
            if (BaileysFlow::where('company_id', $companyId)->where('number_id', $numberId)->where('name', $sample['name'])->exists()) { continue; }
            $flow = BaileysFlow::create(['company_id' => $companyId, 'number_id' => $numberId, 'name' => $sample['name'], 'trigger_keywords' => $sample['keywords'], 'status' => 'draft']);
            $root = BaileysNode::create(['flow_id' => $flow->id] + $sample['root'] + ['sort_order' => 0]);
            $root->update(['reply_id' => 'n' . $root->id]);
            foreach ($sample['children'] as $i => $child) {
                $node = BaileysNode::create(['flow_id' => $flow->id, 'parent_id' => $root->id, 'sort_order' => $i] + $child);
                $node->update(['reply_id' => 'n' . $node->id]);
            }
            $this->log->log($companyId, 'flow.created', "Created sample flow \"{$flow->name}\"", $flow, [], $userId, $numberId);
            $made[] = $flow;
        }
        return $made;
    }

    private function samples(): array
    {
        $reply = fn (string $title, string $message) => ['type' => 'text', 'title' => $title, 'message' => $message];
        return [
            [
                'name' => 'Sample – Support Menu', 'keywords' => ['sample support'],
                'root' => ['type' => 'button', 'message' => 'Hi 👋 Welcome! How can we help you today?'],
                'children' => [
                    $reply('Sales', 'Great! Our sales team will message you here shortly.'),
                    $reply('Support', 'Sorry for the trouble. Our support team will message you here shortly.'),
                    $reply('Talk to agent', 'Connecting you with a team member. Please hold on.'),
                ],
            ],
            [
                'name' => 'Sample – Product Menu', 'keywords' => ['sample menu'],
                'root' => ['type' => 'list', 'message' => 'What are you looking for?'],
                'children' => [
                    $reply('Mobiles', 'Here are our latest mobiles. Reply "agent" to talk to someone.'),
                    $reply('Laptops', 'Here are our laptops for work and study.'),
                    $reply('Accessories', 'Chargers, cases, headphones and more.'),
                    $reply('Offers', 'This week\'s offers are on the way to you.'),
                ],
            ],
            [
                'name' => 'Sample – Ask Name', 'keywords' => ['sample name'],
                'root' => ['type' => 'capture', 'message' => 'What is your name?', 'capture_key' => 'name'],
                'children' => [['type' => 'text', 'message' => 'Thanks! We will get back to you shortly.']],
            ],
        ];
    }
}
