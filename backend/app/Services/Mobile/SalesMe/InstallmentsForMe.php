<?php

namespace App\Services\Mobile\SalesMe;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * GET /app/sales/me/installments?state=missed|upcoming — missed (default) = due today or earlier; upcoming = due after today. Installments to chase: pending / partial, follow-up not switched off, plan not cancelled, and either
 * assigned to me or unassigned on a lead that is mine. Oldest due first. The same "who follows up" rule as the Installments page.
 */
class InstallmentsForMe extends MeList
{
    public function tab(): string
    {
        return 'installments';
    }

    protected function rows(User $u, Request $r, int $offset, int $limit): array
    {
        $cid = (int) $u->company_id;
        $today = now()->toDateString();
        $upcoming = $r->query('state') === 'upcoming';
        $isHr = $u->isOwner() || $u->hasPermission('hr.manage');   // HR may edit / waive installments, anyone following one up may record a payment or a follow-up

        return DB::table('lead_installments as i')->join('lead_installment_plans as p', 'p.id', '=', 'i.plan_id')->join('leads as l', 'l.id', '=', 'i.lead_id')
                ->leftJoin('contacts as c', 'c.id', '=', 'l.contact_id')->leftJoin('users as au', 'au.id', '=', 'i.assigned_to')
                ->where('i.company_id', $cid)->where('p.status', '!=', 'cancelled')->whereNull('l.deleted_at')->where('i.no_followup', false)
                ->whereIn('i.status', ['pending', 'partial'])->where('i.due_date', $upcoming ? '>' : '<=', $today)   // missed = due today or earlier (the due day counts as missed once it is the end date), upcoming = due later
                ->where(fn ($w) => $w->where('i.assigned_to', $u->id)->orWhere(fn ($x) => $x->whereNull('i.assigned_to')->where('l.assigned_to', $u->id)))
                ->orderBy('i.due_date')->orderBy('i.id')->offset($offset)->limit($limit + 1)
                ->get(['i.*', 'au.name as assigned_name', 'l.source', 'l.priority', 'l.stage', 'l.origin_label', 'c.name as cname', 'c.phone as cphone', 'c.email as cemail'])
                ->map(fn ($i) => ['id' => $i->id, 'lead_id' => $i->lead_id, 'name' => $i->cname ?: $i->cphone, 'phone' => $i->cphone, 'title' => $i->cname ?: $i->cphone,
                    'subtitle' => 'Installment #' . $i->seq . ' · ₹' . number_format((float) $i->amount), 'at' => $i->due_date, 'badge' => null, 'overdue' => $i->due_date < $today,
                    'amount' => (float) $i->amount, 'seq' => $i->seq, 'inst' => app(\App\Modules\Lead\Services\InstallmentService::class)->decorate($i), 'is_hr' => $isHr, 'assigned_name' => $i->assigned_name, 'last_followup_at' => $i->last_followup_at, 'priority' => $i->priority, 'source' => $i->source, 'origin' => $i->origin_label, 'stage' => $i->stage, 'email' => $i->cemail])->all();
    }
}
