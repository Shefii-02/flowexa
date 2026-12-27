<?php

namespace App\Modules\Review\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Review\Models\ReviewRequest;
use App\Modules\Review\Services\ReviewAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Reviews in a table: staff see the ones about them, admins see all of them, the staff leaderboard and the closed leads that never got a review. */
class ReviewListController extends Controller
{
    private function scoped(Request $request)
    {
        $u = auth()->user();
        $q = ReviewRequest::where('review_requests.company_id', $u->company_id)->where('review_requests.status', 'submitted');
        $on = fn ($q, int $id) => $q->where(fn ($w) => $w->where('review_requests.primary_staff_id', $id)->orWhereJsonContains('review_requests.staff_ids', $id));
        if (ReviewAccess::isAdmin($u)) { if ($request->filled('staff_id')) { $on($q, (int) $request->staff_id); } }
        else { $on($q, (int) $u->id); }
        return $q;
    }

    public function index(Request $request): JsonResponse
    {
        $q = $this->scoped($request)->join('review_answers as a', 'a.review_request_id', '=', 'review_requests.id')
            ->when($request->filled('rating_max'), fn ($q) => $q->where('a.overall_rating', '<=', (float) $request->rating_max))
            ->when($request->filled('from'), fn ($q) => $q->where('review_requests.submitted_at', '>=', $request->from))
            ->when($request->filled('to'), fn ($q) => $q->where('review_requests.submitted_at', '<=', $request->to . ' 23:59:59'));

        $stats = (clone $q)->selectRaw('count(*) c, avg(a.overall_rating) r')->first();
        $names = DB::table('users')->where('company_id', auth()->user()->company_id)->pluck('name', 'id');
        $page = $q->select('review_requests.*', 'a.answers as a_answers', 'a.overall_rating as a_overall', 'a.comment as a_comment')->orderByDesc('review_requests.submitted_at')->paginate(20);
        $page->getCollection()->transform(function ($r) use ($names) {
            $answers = json_decode($r->getRawOriginal('a_answers') ?? $r->a_answers ?? '[]', true) ?: [];
            return ['id' => $r->id, 'customer_name' => $r->customer_name, 'course' => $r->course, 'staff_id' => $r->primary_staff_id, 'staff' => $names[$r->primary_staff_id] ?? null,
                'overall_rating' => $r->a_overall !== null ? (float) $r->a_overall : null, 'comment' => $r->a_comment, 'submitted_at' => $r->submitted_at,
                'answers' => collect($r->questions)->map(fn ($qq) => ['label' => $qq['label'], 'type' => $qq['type'], 'scale' => $qq['scale'] ?? null, 'answer' => $answers[$qq['key']] ?? null])->all()];
        });
        return response()->json(['reviews' => $page, 'stats' => ['count' => (int) $stats->c, 'avg_rating' => $stats->r !== null ? round((float) $stats->r, 2) : null]]);
    }

    public function summary(): JsonResponse
    {
        $u = auth()->user();
        abort_unless(ReviewAccess::isAdmin($u), 403);
        $names = DB::table('users')->where('company_id', $u->company_id)->pluck('name', 'id');
        $rows = ReviewRequest::where('review_requests.company_id', $u->company_id)->whereNotNull('primary_staff_id')->leftJoin('review_answers as a', 'a.review_request_id', '=', 'review_requests.id')
            ->selectRaw("review_requests.primary_staff_id as staff_id, count(*) as sent, sum(case when review_requests.status = 'submitted' then 1 else 0 end) as submitted, avg(a.overall_rating) as avg_rating, sum(case when a.overall_rating <= 2 then 1 else 0 end) as low_count")
            ->groupBy('review_requests.primary_staff_id')->get();
        return response()->json(['staff' => $rows->map(fn ($r) => ['staff_id' => (int) $r->staff_id, 'name' => $names[$r->staff_id] ?? 'Unknown', 'sent' => (int) $r->sent, 'submitted' => (int) $r->submitted,
            'response_rate' => $r->sent ? round($r->submitted / $r->sent * 100) : 0, 'avg_rating' => $r->avg_rating !== null ? round((float) $r->avg_rating, 2) : null, 'low_count' => (int) $r->low_count])
            ->sortByDesc(fn ($r) => $r['avg_rating'] ?? -1)->values()]);
    }

    public function notReviewed(): JsonResponse
    {
        $u = auth()->user();
        abort_unless(ReviewAccess::isAdmin($u), 403);
        $rows = DB::table('leads')->leftJoin('contacts as c', 'c.id', '=', 'leads.contact_id')
            ->where('leads.company_id', $u->company_id)->where('leads.stage', 'enrolled')->whereNull('leads.deleted_at')
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('review_requests as rr')->whereColumn('rr.lead_id', 'leads.id')->where('rr.status', 'submitted'))
            ->orderByDesc('leads.enrolled_at')->limit(100)->get(['leads.id', 'leads.enrolled_at', 'leads.assigned_to', 'c.name as customer_name', 'c.phone as customer_phone']);
        $last = ReviewRequest::whereIn('lead_id', $rows->pluck('id'))->orderBy('id')->pluck('status', 'lead_id');
        $names = DB::table('users')->where('company_id', $u->company_id)->pluck('name', 'id');
        return response()->json(['leads' => $rows->map(fn ($l) => ['lead_id' => (int) $l->id, 'customer_name' => $l->customer_name, 'customer_phone' => $l->customer_phone, 'enrolled_at' => $l->enrolled_at,
            'staff' => $names[$l->assigned_to] ?? null, 'request_status' => $last[$l->id] ?? null])]);
    }
}
