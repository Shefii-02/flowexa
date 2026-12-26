<?php

namespace App\Modules\Lead\Services;

use App\Models\Lead;
use App\Models\LeadEvent;
use App\Modules\Lead\Exceptions\LeadHandoverException;
use App\Services\UserNotifier;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Temporary assignments that wait for the company owner. The cover is created only on approval, by the normal handover service; who asked is kept. */
class CoverRequestService
{
    public function __construct(private LeadHandoverService $handovers) {}

    public function request(Lead $lead, int $toUserId, Carbon $endsOn, string $reason, ?string $notes, bool $moveLead, ?int $by): object
    {
        $closed = array_merge(LeadStageService::keysOfType($lead->company_id, 'won'), LeadStageService::keysOfType($lead->company_id, 'lost'));
        if (in_array($lead->stage, $closed, true)) { throw new LeadHandoverException('This lead is already closed, so it needs no cover.'); }
        if ($endsOn->copy()->endOfDay()->lte(now())) { throw new LeadHandoverException('The cover must end today or later.'); }
        return DB::transaction(function () use ($lead, $toUserId, $endsOn, $reason, $notes, $moveLead, $by) {
            Lead::whereKey($lead->id)->lockForUpdate()->first();
            if (DB::table('lead_cover_requests')->where('lead_id', $lead->id)->where('status', 'pending')->exists()) { throw new LeadHandoverException('This lead already has an assignment waiting for approval.'); }
            $id = DB::table('lead_cover_requests')->insertGetId(['company_id' => $lead->company_id, 'lead_id' => $lead->id, 'from_user_id' => $this->handovers->holderId($lead) ?: null, 'to_user_id' => $toUserId, 'ends_on' => $endsOn->toDateString(),
                'reason' => $reason, 'notes' => $notes, 'move_lead' => $moveLead, 'requested_by' => $by, 'status' => 'pending', 'created_at' => now(), 'updated_at' => now()]);
            LeadEvent::create(['lead_id' => $lead->id, 'company_id' => $lead->company_id, 'user_id' => $by, 'event' => 'cover_requested', 'payload' => ['request' => $id, 'to' => $toUserId, 'until' => $endsOn->toDateString()]]);
            $this->tellOwners((int) $lead->company_id, 'Assignment needs approval', 'Lead #' . $lead->id . ' — a temporary assignment is waiting for you.', $lead->id);
            return DB::table('lead_cover_requests')->find($id);
        });
    }

    public function approve(int $id, int $by, ?string $note): object
    {
        return DB::transaction(function () use ($id, $by, $note) {
            $r = $this->pending($id);
            $lead = Lead::findOrFail($r->lead_id);
            $h = $this->handovers->temporary($lead, (int) $r->to_user_id, Carbon::parse($r->ends_on), $r->reason ?: 'admin_decision', $r->notes, $by, (bool) $r->move_lead);   // throws (and nothing is saved) if it can no longer be done
            DB::table('lead_cover_requests')->where('id', $id)->update(['status' => 'approved', 'decided_by' => $by, 'decided_at' => now(), 'decision_note' => $note, 'handover_id' => $h->id, 'updated_at' => now()]);
            LeadEvent::create(['lead_id' => $lead->id, 'company_id' => $lead->company_id, 'user_id' => $by, 'event' => 'cover_approved', 'payload' => ['request' => $id, 'handover' => $h->id, 'note' => $note]]);
            $this->tell([(int) $r->requested_by], (int) $r->company_id, 'Assignment approved', 'Lead #' . $lead->id . ' — the temporary assignment was approved.', $lead->id);
            return DB::table('lead_cover_requests')->find($id);
        });
    }

    public function reject(int $id, string $note, int $by): object
    {
        if (trim($note) === '') { throw ValidationException::withMessages(['note' => 'Please say why it is rejected.']); }
        return DB::transaction(function () use ($id, $note, $by) {
            $r = $this->pending($id);
            DB::table('lead_cover_requests')->where('id', $id)->update(['status' => 'rejected', 'decided_by' => $by, 'decided_at' => now(), 'decision_note' => $note, 'updated_at' => now()]);
            LeadEvent::create(['lead_id' => $r->lead_id, 'company_id' => $r->company_id, 'user_id' => $by, 'event' => 'cover_rejected', 'payload' => ['request' => $id, 'note' => $note]]);
            $this->tell([(int) $r->requested_by], (int) $r->company_id, 'Assignment rejected', 'Lead #' . $r->lead_id . ' — ' . $note, (int) $r->lead_id);
            return DB::table('lead_cover_requests')->find($id);
        });
    }

    private function pending(int $id): object
    {
        $r = DB::table('lead_cover_requests')->where('id', $id)->lockForUpdate()->first();
        if (!$r) { abort(404); }
        if ($r->status !== 'pending') { throw ValidationException::withMessages(['status' => 'This request was already ' . $r->status . '.']); }
        return $r;
    }

    private function tellOwners(int $companyId, string $title, string $body, int $leadId): void
    {
        $ids = (\Illuminate\Support\Facades\Schema::hasTable('roles') && \Illuminate\Support\Facades\Schema::hasColumn('users', 'role_id'))
            ? DB::table('users')->join('roles', 'roles.id', '=', 'users.role_id')->where('users.company_id', $companyId)->where('users.is_active', true)->where('roles.name', 'owner')->pluck('users.id')->map(fn ($i) => (int) $i)->all() : [];
        $this->tell($ids, $companyId, $title, $body, $leadId);
    }

    private function tell(array $ids, int $companyId, string $title, string $body, int $leadId): void
    {
        $ids = array_values(array_unique(array_filter($ids)));
        if (!$ids) { return; }
        try { DB::afterCommit(fn () => UserNotifier::record($ids, $companyId, 'lead_handover', $title, $body, ['lead_id' => $leadId, 'action' => 'lead'])); }
        catch (\Throwable $e) { \Illuminate\Support\Facades\Log::warning('Cover request notification failed: ' . $e->getMessage()); }
    }
}
