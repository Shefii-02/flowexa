<?php

namespace App\Modules\Hr\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Hr\Models\HrSetting;
use App\Modules\Hr\Models\HrWfhDate;
use App\Modules\Hr\Models\HrWfhRequest;
use App\Modules\Hr\Support\HrNotifier;
use App\Modules\Hr\Support\WfhService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/** Work from home: staff send several dates for approval; HR (leave approvers) decide. HR sets the monthly limit in Office details. */
class WfhController extends Controller
{
    public function __construct(private readonly WfhService $svc, private readonly HrNotifier $notifier) {}

    private function cid(): int { return (int) auth()->user()->company_id; }

    private function canApprove(): bool
    {
        $u = auth()->user();
        return $u->isOwner() || $u->isSuperAdmin() || $u->hasAnyPermission(['hr.leave.approve', 'hr.manage']);
    }

    private function find(int $id): HrWfhRequest
    {
        return HrWfhRequest::where('company_id', $this->cid())->findOrFail($id);
    }

    /** GET hr/wfh — my requests; with scope=team an approver sees everyone's (filter: status, user_id). */
    public function index(Request $request): JsonResponse
    {
        $q = HrWfhRequest::where('company_id', $this->cid())->with('dates', 'user:id,name,avatar', 'reviewer:id,name')
            ->when($request->filled('status'), fn ($x) => $x->where('status', (string) $request->query('status')))
            ->orderByRaw("CASE status WHEN 'pending' THEN 0 ELSE 1 END")->orderByDesc('id');
        if ($request->query('scope') === 'team' && $this->canApprove()) {
            $q->when($request->filled('user_id'), fn ($x) => $x->where('user_id', $request->integer('user_id')));
        } else {
            $q->where('user_id', auth()->id());
        }

        return response()->json($q->paginate(50));
    }

    /** GET hr/wfh/summary?month=YYYY-MM — my limit / used / left for the month, and my days in it (so the calendar can mark them). */
    public function summary(Request $request): JsonResponse
    {
        $month = (string) $request->query('month', now()->format('Y-m'));
        abort_unless(preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month), 422, 'Month must look like 2027-03.');
        $from = Carbon::createFromFormat('!Y-m', $month)->startOfMonth();
        $days = HrWfhDate::where('company_id', $this->cid())->where('user_id', auth()->id())->whereIn('status', ['pending', 'approved'])
            ->whereBetween('date', [$from->toDateString(), $from->copy()->endOfMonth()->toDateString()])->orderBy('date')->get(['date', 'status'])
            ->map(fn ($d) => ['date' => $d->date->toDateString(), 'status' => $d->status])->values();

        return response()->json(['summary' => $this->svc->summary($this->cid(), (int) auth()->id(), $month), 'days' => $days]);
    }

    public function store(Request $request): JsonResponse
    {
        $d = $request->validate(['dates' => ['required', 'array'], 'dates.*' => ['required', 'string', 'max:10'], 'reason' => ['nullable', 'string', 'max:500']]);
        $r = $this->svc->request($this->cid(), (int) auth()->id(), $d['dates'], $d['reason'] ?? null);

        $n = $r->dates->count();
        $this->notifier->notify(
            HrSetting::forCompany($this->cid())->leave_request_notify_user_ids, 'hr_wfh_request', '🏠 Work-from-home request',
            auth()->user()->name . " asked to work from home for {$n} " . ($n === 1 ? 'day' : 'days') . ': ' . $this->listDates($r) . ' — needs review',
            ['request_id' => $r->id, 'user_id' => auth()->id()],
        );

        return response()->json(['data' => $r], 201);
    }

    public function cancel(int $id): JsonResponse
    {
        return response()->json(['data' => $this->svc->cancel($this->find($id), (int) auth()->id())]);
    }

    public function review(Request $request, int $id): JsonResponse
    {
        abort_unless($this->canApprove(), 403, 'No approval permission.');
        $d = $request->validate(['decision' => 'required|in:approved,rejected', 'note' => 'nullable|string|max:500']);
        $r = $this->svc->review($this->find($id), $d['decision'], $d['note'] ?? null, (int) auth()->id());

        $this->notifier->notify(
            [(int) $r->user_id], 'hr_wfh_reviewed', $d['decision'] === 'approved' ? '✅ Work from home approved' : '❌ Work from home rejected',
            'Your request for ' . $this->listDates($r) . ' was ' . $d['decision'] . (!empty($d['note']) ? ": {$d['note']}" : '.'),
            ['request_id' => $r->id],
        );

        return response()->json(['data' => $r->load('user:id,name,avatar', 'reviewer:id,name')]);
    }

    private function listDates(HrWfhRequest $r): string
    {
        $dates = $r->dates->map(fn ($d) => Carbon::parse($d->date)->format('j M'));

        return $dates->count() > 6 ? $dates->take(6)->implode(', ') . ' +' . ($dates->count() - 6) . ' more' : $dates->implode(', ');
    }
}
