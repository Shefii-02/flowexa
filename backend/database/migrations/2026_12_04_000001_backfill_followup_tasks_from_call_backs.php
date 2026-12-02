<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Before this, a "next follow-up" typed into a call log was kept only on the call (lead_activities.next_follow_up_at) — the lead moved to
     * Follow up, but no follow-up task existed, so Today's / Missed follow-ups (which count tasks) showed 0 for it. Every lead's latest such
     * date becomes its one follow-up task now: open when nothing happened after it, done when the lead was contacted again afterwards.
     * Leads that already have an open follow-up task, and closed leads, are left alone.
     */
    public function up(): void
    {
        $rows = DB::table('lead_activities as a')->join('leads as l', 'l.id', '=', 'a.lead_id')->whereNull('l.deleted_at')
            ->whereNotNull('a.next_follow_up_at')->whereNotIn('l.stage', ['enrolled', 'lost'])
            ->whereRaw('a.id = (SELECT MAX(a2.id) FROM lead_activities a2 WHERE a2.lead_id = a.lead_id AND a2.next_follow_up_at IS NOT NULL)')
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('crm_tasks as t')->whereColumn('t.lead_id', 'a.lead_id')->where('t.type', 'followup')->where('t.status', 'open'))
            ->select(['a.id', 'a.company_id', 'a.lead_id', 'a.user_id', 'a.notes', 'a.next_follow_up_at', 'l.contact_id', 'l.assigned_to'])
            ->orderBy('a.id')->get();

        foreach ($rows->chunk(500) as $chunk) {
            $insert = [];
            foreach ($chunk as $r) {
                $later = DB::table('lead_activities')->where('lead_id', $r->lead_id)->where('happened_at', '>', $r->next_follow_up_at)->orderBy('happened_at')->value('happened_at');
                $insert[] = [
                    'company_id' => $r->company_id, 'lead_id' => $r->lead_id, 'contact_id' => $r->contact_id, 'type' => 'followup',
                    'title' => $r->notes ? mb_substr($r->notes, 0, 60) : 'Follow up', 'description' => $r->notes, 'priority' => 'medium',
                    'status' => $later ? 'done' : 'open', 'due_at' => $r->next_follow_up_at, 'completed_at' => $later,
                    'assigned_to' => $r->assigned_to ?: $r->user_id, 'created_by' => $r->user_id, 'created_at' => now(), 'updated_at' => now(),
                ];
            }
            DB::table('crm_tasks')->insert($insert);
        }
    }

    public function down(): void
    {
        // the tasks are real data now — nothing to undo
    }
};
