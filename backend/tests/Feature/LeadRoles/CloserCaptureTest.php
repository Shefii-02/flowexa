<?php

namespace Tests\Feature\LeadRoles;

use App\Modules\Lead\Services\LeadRoleService;
use Illuminate\Support\Facades\DB;
use Tests\Feature\ApprovedAdmissions\ApprovalTestCase;

class CloserCaptureTest extends ApprovalTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        (require base_path('database/migrations/2027_01_20_000001_create_lead_roles.php'))->up();
    }

    public function test_enrolling_a_lead_records_the_person_who_did_it_as_closer_once(): void
    {
        $lead = $this->lead(false, 'new');
        $this->actingAs(\App\Models\User::find(self::LEAD_BOSS));
        $lead->update(['stage' => 'enrolled']);
        $lead->update(['stage' => 'lost']);
        $lead->update(['stage' => 'enrolled']);
        $closers = app(LeadRoleService::class)->holders($lead, 'closer');
        $this->assertSame([self::LEAD_BOSS], $closers->pluck('user_id')->map(fn ($v) => (int) $v)->all());
    }

    public function test_recording_a_payment_makes_the_recorder_the_receiver_and_leaves_the_closer_alone(): void
    {
        $lead = $this->lead(false, 'new');
        $svc = app(LeadRoleService::class);
        $svc->add($lead, 'closer', self::STAFF, null, null);
        $svc->addReceiver($lead, self::LEAD_BOSS);
        $this->assertSame([self::LEAD_BOSS], $svc->holders($lead, 'receiver')->pluck('user_id')->map(fn ($v) => (int) $v)->all());
        $this->assertSame([self::STAFF], $svc->holders($lead, 'closer')->pluck('user_id')->map(fn ($v) => (int) $v)->all());
    }
}
