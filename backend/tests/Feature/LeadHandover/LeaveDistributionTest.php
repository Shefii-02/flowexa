<?php

namespace Tests\Feature\LeadHandover;

use App\Models\Lead;
use App\Modules\Lead\Models\LeadHandover;
use App\Modules\Lead\Services\LeadHandoverService;
use Illuminate\Support\Facades\DB;

class LeaveDistributionTest extends HandoverTestCase
{
    private function rules(array $r): void
    {
        DB::table('companies')->where('id', self::CO)->update(['settings' => json_encode(['lead_rules' => $r])]);
    }

    private function until(): \Illuminate\Support\Carbon { return now()->addDays(3); }

    public function test_even_distribution_spreads_leads_equally_among_the_present_staff(): void
    {
        for ($i = 0; $i < 6; $i++) { $this->lead(self::A); }
        $r = app(LeadHandoverService::class)->coverLeave(self::CO, self::A, $this->until(), 'even', null, [self::B, self::C, self::D]);
        $this->assertSame(6, $r['covered']);
        $this->assertSame([2, 2, 2], array_map(fn ($u) => Lead::where('assigned_to', $u)->count(), [self::B, self::C, self::D]));
        $this->assertSame(6, Lead::where('original_owner_id', self::A)->count());   // ownership never moves
    }

    public function test_least_loaded_prefers_the_emptiest_person(): void
    {
        for ($i = 0; $i < 3; $i++) { $this->lead(self::B); }
        $this->lead(self::D);
        for ($i = 0; $i < 2; $i++) { $this->lead(self::A); }
        app(LeadHandoverService::class)->coverLeave(self::CO, self::A, $this->until(), 'least_loaded', null, [self::B, self::C, self::D]);
        $this->assertSame(2, Lead::where('assigned_to', self::C)->count());
    }

    public function test_keep_leaves_the_follow_up_with_the_cover_and_the_owner_untouched(): void
    {
        $this->rules(['leave_return' => 'keep']);
        $lead = $this->lead(self::A);
        $t = $this->task($lead, self::A);
        $svc = app(LeadHandoverService::class);
        $h = $svc->temporary($lead, self::B, now()->addDay(), 'staff_on_leave', null, self::D);
        $h->update(['ends_at' => now()->subMinute()]);
        $svc->recallDue(true);
        $this->assertSame(self::B, (int) $lead->fresh()->assigned_to);
        $this->assertSame(self::B, (int) $t->fresh()->assigned_to);
        $this->assertSame(self::A, (int) $lead->fresh()->original_owner_id);
        $this->assertSame('kept', $h->fresh()->status);
    }

    public function test_ask_waits_for_a_decision_then_restore_hands_it_back(): void
    {
        $this->rules(['leave_return' => 'ask']);
        $lead = $this->lead(self::A);
        $svc = app(LeadHandoverService::class);
        $h = $svc->temporary($lead, self::B, now()->addDay(), 'staff_on_leave', null, self::D);
        $h->update(['ends_at' => now()->subMinute()]);
        $svc->recallDue(true);
        $this->assertSame('to_decide', $h->fresh()->status);
        $this->assertSame(self::B, (int) $lead->fresh()->assigned_to);
        $svc->returnDecision($h->fresh(), 'restore', self::D);
        $this->assertSame(self::A, (int) $lead->fresh()->assigned_to);
        $this->assertSame('recalled', $h->fresh()->status);
    }

    public function test_restore_is_the_default_and_recalls_as_today(): void
    {
        $lead = $this->lead(self::A);
        $svc = app(LeadHandoverService::class);
        $h = $svc->temporary($lead, self::B, now()->addDay(), 'staff_on_leave', null, self::D);
        $h->update(['ends_at' => now()->subMinute()]);
        $svc->recallDue(true);
        $this->assertSame(self::A, (int) $lead->fresh()->assigned_to);
    }
}
