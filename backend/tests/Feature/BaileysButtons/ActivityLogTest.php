<?php

namespace Tests\Feature\BaileysButtons;

use App\Models\User;
use App\Modules\BaileysButtons\Models\BaileysActivityLog;
use App\Modules\BaileysButtons\Services\ActivityLogger;

class ActivityLogTest extends BaileysTestCase
{
    private function actAs(int $companyId): void
    {
        $this->withoutMiddleware();
        $u = new User(); $u->forceFill(['id' => 7, 'company_id' => $companyId]);
        $this->actingAs($u);
    }

    public function test_log_writes_a_row(): void
    {
        $c = $this->makeCompany();
        app(ActivityLogger::class)->log($c->id, 'flow.created', 'Created flow "Menu"', null, ['x' => 1], 7);

        $row = BaileysActivityLog::first();
        $this->assertSame([$c->id, 'flow.created', 'Created flow "Menu"', 7, ['x' => 1]], [$row->company_id, $row->type, $row->summary, $row->user_id, $row->meta]);
    }

    public function test_endpoint_returns_only_own_company_rows_newest_first(): void
    {
        $a = $this->makeCompany(); $b = $this->makeCompany(['baileys_session_id' => 'c2']);
        $log = app(ActivityLogger::class);
        $log->log($a->id, 'flow.created', 'first');
        $log->log($b->id, 'flow.created', 'other company');
        $log->log($a->id, 'flow.updated', 'second');
        $this->actAs($a->id);

        $r = $this->getJson('/api/v1/baileys/activity')->assertOk();
        $this->assertSame(['second', 'first'], collect($r->json('data'))->pluck('summary')->all());
    }

    public function test_type_and_date_filters(): void
    {
        $a = $this->makeCompany();
        $log = app(ActivityLogger::class);
        $log->log($a->id, 'flow.created', 'old');
        BaileysActivityLog::query()->update(['created_at' => '2026-01-01 10:00:00']);
        $log->log($a->id, 'flow.created', 'new created');
        $log->log($a->id, 'survey.created', 'new survey');
        $this->actAs($a->id);

        $byType = $this->getJson('/api/v1/baileys/activity?type=survey.created')->json('data');
        $this->assertSame(['new survey'], array_column($byType, 'summary'));

        $byDate = $this->getJson('/api/v1/baileys/activity?from=2026-06-01')->json('data');
        $this->assertEqualsCanonicalizing(['new created', 'new survey'], array_column($byDate, 'summary'));
    }

    public function test_number_filter_and_number_id_are_stored(): void
    {
        $a = $this->makeCompany();
        $log = app(ActivityLogger::class);
        $log->log($a->id, 'flow.created', 'on one', null, [], null, 1);
        $log->log($a->id, 'flow.created', 'on two', null, [], null, 2);
        $this->actAs($a->id);

        $this->assertSame(['on two'], array_column($this->getJson('/api/v1/baileys/activity?number_id=2')->json('data'), 'summary'));
        $this->assertSame(2, $this->getJson('/api/v1/baileys/activity')->json('data.0.number_id'));
    }
}
