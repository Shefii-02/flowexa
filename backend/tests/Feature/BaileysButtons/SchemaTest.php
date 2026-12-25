<?php

namespace Tests\Feature\BaileysButtons;

use App\Modules\BaileysButtons\Models\BaileysFlow;
use App\Modules\BaileysButtons\Models\BaileysNode;
use Illuminate\Support\Facades\Schema;

class SchemaTest extends BaileysTestCase
{
    public function test_all_baileys_tables_and_company_limit_column_exist(): void
    {
        foreach (['baileys_flows', 'baileys_nodes', 'baileys_flow_sessions', 'baileys_surveys', 'baileys_survey_questions',
                  'baileys_survey_responses', 'baileys_survey_answers', 'baileys_activity_logs'] as $t) {
            $this->assertTrue(Schema::hasTable($t), "missing table $t");
        }
        $this->assertTrue(Schema::hasColumn('companies', 'baileys_node_limit'));
    }

    public function test_children_are_ordered_by_sort_order(): void
    {
        $c = $this->makeCompany();
        $f = BaileysFlow::create(['company_id' => $c->id, 'name' => 'F']);
        $root = BaileysNode::create(['flow_id' => $f->id, 'type' => 'button', 'title' => 'root', 'sort_order' => 0]);
        BaileysNode::create(['flow_id' => $f->id, 'parent_id' => $root->id, 'type' => 'text', 'title' => 'b', 'sort_order' => 2]);
        BaileysNode::create(['flow_id' => $f->id, 'parent_id' => $root->id, 'type' => 'text', 'title' => 'a', 'sort_order' => 1]);

        $this->assertSame(['a', 'b'], $root->children->pluck('title')->all());
        $this->assertSame([], $f->fresh()->trigger_keywords);
    }
}
