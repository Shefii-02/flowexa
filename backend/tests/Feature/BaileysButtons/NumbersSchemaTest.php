<?php

namespace Tests\Feature\BaileysButtons;

use App\Modules\BaileysButtons\Models\BaileysFlow;
use App\Modules\BaileysButtons\Models\BaileysNumber;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class NumbersSchemaTest extends BaileysTestCase
{
    public function test_numbers_and_webhook_log_tables_and_number_id_columns_exist(): void
    {
        $this->assertTrue(Schema::hasTable('baileys_numbers'));
        $this->assertTrue(Schema::hasTable('baileys_webhook_logs'));
        foreach (['baileys_flows', 'baileys_surveys', 'baileys_flow_sessions', 'baileys_survey_responses', 'baileys_activity_logs'] as $t) {
            $this->assertTrue(Schema::hasColumn($t, 'number_id'), "$t.number_id");
        }
        $this->assertTrue(Schema::hasColumn('companies', 'baileys_number_limit'));
    }

    public function test_backfill_gives_an_existing_session_a_main_number_and_attaches_its_rows(): void
    {
        $c = $this->makeCompany(['baileys_session_id' => 'c7']);
        $none = $this->makeCompany(['baileys_session_id' => null]);
        $flow = BaileysFlow::create(['company_id' => $c->id, 'name' => 'Old flow']);
        $other = BaileysFlow::create(['company_id' => $none->id, 'name' => 'No session flow']);
        DB::table('baileys_activity_logs')->insert(['company_id' => $c->id, 'type' => 'flow.created', 'summary' => 'x']);

        (require base_path('database/migrations/2027_01_14_000001_create_baileys_numbers.php'))->backfill();
        (require base_path('database/migrations/2027_01_14_000001_create_baileys_numbers.php'))->backfill();   // safe to repeat

        $n = BaileysNumber::where('company_id', $c->id)->get();
        $this->assertCount(1, $n);
        $this->assertSame(['Main number', 'c7'], [$n[0]->label, $n[0]->session_id]);
        $this->assertSame($n[0]->id, $flow->fresh()->number_id);
        $this->assertSame($n[0]->id, (int) DB::table('baileys_activity_logs')->value('number_id'));
        $this->assertNull($other->fresh()->number_id);
        $this->assertSame(0, BaileysNumber::where('company_id', $none->id)->count());
    }
}
