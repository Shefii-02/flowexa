<?php

namespace App\Modules\Hr\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Hr\Models\HrAttendance;
use App\Modules\Hr\Models\HrCompOff;
use App\Modules\Hr\Models\HrLeaveEncashment;
use App\Modules\Hr\Models\HrLeaveRequest;
use App\Modules\Hr\Models\HrLeaveType;
use App\Modules\Hr\Models\HrSetting;
use App\Modules\Hr\Support\AttendanceService;
use App\Modules\Hr\Support\HrNotifier;
use App\Modules\Hr\Support\LeaveBalanceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class LeaveController extends Controller
{
    public function __construct(
        private readonly AttendanceService $svc,
        private readonly HrNotifier $notifier,
        private readonly LeaveBalanceService $balances,
    ) {}

    private function companyId(): int
    {
        return (int) auth()->user()->company_id;
    }

    private function canApprove(): bool
    {
        $u = auth()->user();
        return $u->isOwner() || $u->isSuperAdmin() || $u->hasAnyPermission(['hr.leave.approve', 'hr.manage']);
    }

    /** Days of one leave type already taken or waiting for approval in a calendar year (cancelled / rejected do not count). */
    private function usedDays(int $userId, int $typeId, int $year, ?int $exceptId = null): float
    {
        return (float) HrLeaveRequest::where('company_id', $this->companyId())->where('user_id', $userId)->where('leave_type_id', $typeId)
            ->whereIn('status', ['approved', 'pending'])->whereYear('start_date', $year)
            ->when($exceptId, fn ($q) => $q->where('id', '!=', $exceptId))->sum('days');
    }

    /** Active leave types, each with this person's balance: entitled, carried over, used, waiting, encashed and what is available (left; null = no limit). */
    public function types(Request $request): JsonResponse
    {
        $uid = (int) auth()->id(); $cid = $this->companyId();
        // an approver entering leave for someone sees that person's balances
        if ($request->filled('user_id') && $this->canApprove() && \App\Models\User::where('company_id', $cid)->whereKey($request->integer('user_id'))->exists()) { $uid = $request->integer('user_id'); }
        // the Comp Off type appears once the person has any credit (or the company already uses it)
        $rows = HrLeaveType::where('company_id', $cid)->where('is_active', true)->orderBy('sort_order')->get()
            ->filter(fn ($t) => $this->balances->ineligibleReason($t, $uid) === null)   // a type for the other gender is not offered
            ->map(function ($t) use ($uid, $cid) {
                $b = $this->balances->balance($cid, $uid, $t);
                return $t->toArray() + $b + ['used' => $b['used'] + $b['pending'], 'left' => $b['available']];
            })->filter(fn ($t) => !($t['is_comp_off'] ?? false) || $t['entitled'] > 0 || $t['used'] > 0)->values();

        return response()->json(['data' => $rows]);
    }

    /** GET /hr/leave?scope=mine|team&status= */
    public function index(Request $request): JsonResponse
    {
        $q = HrLeaveRequest::where('company_id', $this->companyId())
            ->with('leaveType:id,name,color', 'user:id,name,avatar', 'reviewer:id,name')
            ->when($request->filled('status'), fn ($x) => $x->where('status', $request->string('status')))
            // Day filter: requests that cover this date (start_date .. end_date span it).
            ->when($request->filled('date'), fn ($x) => $x
                ->whereDate('start_date', '<=', $request->date('date'))
                ->whereDate('end_date', '>=', $request->date('date')))
            // Range filter: requests overlapping [from, to].
            ->when($request->filled('from'), fn ($x) => $x->whereDate('end_date', '>=', $request->date('from')))
            ->when($request->filled('to'), fn ($x) => $x->whereDate('start_date', '<=', $request->date('to')))
            ->orderByDesc('start_date');

        if ($request->query('scope') === 'team' && $this->canApprove()) {
            $q->when($request->filled('user_id'), fn ($x) => $x->where('user_id', $request->integer('user_id')));
        } else {
            $q->where('user_id', auth()->id());
        }

        return response()->json($q->paginate(50));
    }

    /** POST /hr/leave — your own leave, or (with user_id, for HR / leave approvers) leave entered on behalf of a staff member: approved straight away. */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'leave_type_id' => ['required', Rule::exists('hr_leave_types', 'id')->where('company_id', $this->companyId())],
            'start_date'    => 'required|date',
            'end_date'      => 'required|date|after_or_equal:start_date',
            'half_day'      => 'boolean',
            'half_day_session' => 'nullable|in:first_half,second_half',
            'reason'        => 'nullable|string|max:1000',
            'user_id'       => 'nullable|integer',
        ]);

        // who the leave is for: the caller, unless an approver names a staff member of this company
        $uid = (int) auth()->id();
        $onBehalf = false;
        if (!empty($data['user_id']) && (int) $data['user_id'] !== $uid) {
            abort_unless($this->canApprove(), 403, 'Only HR / leave approvers can apply leave for someone else.');
            $person = \App\Models\User::where('company_id', $this->companyId())->where('is_active', true)->find($data['user_id']);
            if (!$person) { throw ValidationException::withMessages(['user_id' => 'Pick an active staff member of your company.']); }
            $uid = (int) $person->id; $onBehalf = true;
        }

        $start = Carbon::parse($data['start_date'])->startOfDay();
        $end = Carbon::parse($data['end_date'])->startOfDay();
        // only working days count: weekly offs and company holidays inside the range are not leave
        $days = $this->svc->leaveDays($this->companyId(), $uid, $start, $end);
        if ($days <= 0) {
            throw ValidationException::withMessages(['start_date' => 'Those dates are a weekly off or a holiday — no leave is needed.']);
        }
        if ($data['half_day'] ?? false) { $days = 0.5; }

        $type = HrLeaveType::where('company_id', $this->companyId())->findOrFail($data['leave_type_id']);
        if (!$type->is_active) {
            throw ValidationException::withMessages(['leave_type_id' => "{$type->name} is not available right now."]);
        }
        if ($why = $this->balances->ineligibleReason($type, $uid)) {
            throw ValidationException::withMessages(['leave_type_id' => $why]);
        }
        if (($data['half_day'] ?? false) && !$start->equalTo($end)) {
            throw ValidationException::withMessages(['half_day' => 'A half day is a single date — choose the same start and end date.']);
        }
        // no second request over days already covered by an approved / waiting one
        $session = ($data['half_day'] ?? false) ? ($data['half_day_session'] ?? 'first_half') : null;
        $clash = HrLeaveRequest::where('company_id', $this->companyId())->where('user_id', $uid)->whereIn('status', ['approved', 'pending'])
            ->whereDate('start_date', '<=', $end)->whereDate('end_date', '>=', $start)
            // a morning half day and an afternoon half day on the same date are two different halves, not a clash
            ->when($session, fn ($q) => $q->where(fn ($w) => $w->where('half_day', false)->orWhereNull('half_day_session')->orWhere('half_day_session', $session)))->first();
        if ($clash) {
            throw ValidationException::withMessages(['start_date' => ($onBehalf ? 'They already have' : 'You already have') . ' leave on ' . Carbon::parse($clash->start_date)->format('d M') . ' → ' . Carbon::parse($clash->end_date)->format('d M') . ' (' . $clash->status . ').']);
        }
        // what is really available: allowance (all at once or accrued to the leave date) + carried forward − taken − encashed; comp-off is its approved credits
        $bal = $this->balances->balance($this->companyId(), $uid, $type, $start);
        if (!$bal['unlimited'] && $days > $bal['available'] + 0.001) {
            throw ValidationException::withMessages(['leave_type_id' => "Only " . $bal['available'] . " day(s) of {$type->name} available" . ($type->is_comp_off ? '' : ($type->accrual === 'monthly' ? ' by then (it accrues monthly)' : ' this year')) . " — you asked for {$days}."]);
        }
        $settings = HrSetting::forCompany($this->companyId());
        $autoApprove = $onBehalf || !$type->requires_approval || $settings->leave_auto_approve;   // leave an approver enters for someone is already approved

        $leave = HrLeaveRequest::create([
            'company_id'    => $this->companyId(),
            'user_id'       => $uid,
            'leave_type_id' => $type->id,
            'start_date'    => $start,
            'end_date'      => $end,
            'days'          => $days,
            'half_day'      => (bool) ($data['half_day'] ?? false),
            'half_day_session' => $session,
            'reason'        => $data['reason'] ?? null,
            'status'        => $autoApprove ? 'approved' : 'pending',
            'reviewed_by'   => $autoApprove ? auth()->id() : null,
            'reviewed_at'   => $autoApprove ? now() : null,
        ]);

        if ($autoApprove) {
            $this->applyToAttendance($leave);
            $this->afterApproval($leave);
            $this->handOverIfAway($leave);
        }

        $this->notifier->notify(
            $settings->leave_request_notify_user_ids,
            'hr_leave_request',
            $autoApprove ? '🏖️ Leave request (auto-approved)' : '🏖️ New leave request',
            ($onBehalf ? auth()->user()->name . ' applied for ' . $person->name . ' — ' : auth()->user()->name . ' requested ') . "{$type->name}: "
                . $start->format('d M') . ' → ' . $end->format('d M')
                . ($autoApprove ? ' (auto-approved)' : ' — needs review'),
            ['leave_id' => $leave->id, 'user_id' => $uid],
        );
        if ($onBehalf) {
            \App\Services\StaffPush::toStaff($uid, 'leave_request_updates', 'leave_applied', 'Leave recorded for you', "{$type->name}: " . $start->format('d M') . ($start->equalTo($end) ? '' : ' → ' . $end->format('d M')) . ' (entered by ' . auth()->user()->name . ')', ['action' => 'open_leave']);
        }

        return response()->json(['data' => $leave->load('leaveType')], 201);
    }

    /** POST /hr/leave/{id}/cancel — requester withdraws a pending / future leave. */
    public function cancel(int $id): JsonResponse
    {
        $leave = HrLeaveRequest::where('company_id', $this->companyId())
            ->where('user_id', auth()->id())->findOrFail($id);

        if ($leave->status === 'rejected' || $leave->end_date->isPast()) {
            throw ValidationException::withMessages(['leave' => 'This leave can no longer be cancelled.']);
        }

        $leave->update(['status' => 'cancelled']);
        $this->clearFromAttendance($leave);

        return response()->json(['data' => $leave->fresh()]);
    }

    /** POST /hr/leave/{id}/review — approve / reject (permission-gated). */
    public function review(Request $request, int $id): JsonResponse
    {
        abort_unless($this->canApprove(), 403, 'No leave-approval permission.');

        $data = $request->validate([
            'decision' => 'required|in:approved,rejected',
            'note'     => 'nullable|string|max:500',
        ]);

        $leave = HrLeaveRequest::where('company_id', $this->companyId())->findOrFail($id);
        // a decision is made once: a rejected / cancelled / approved request cannot be flipped later (that skipped the yearly quota check)
        if ($leave->status !== 'pending') {
            throw ValidationException::withMessages(['decision' => "This request is already {$leave->status}. Ask for a new leave request instead."]);
        }
        if ($data['decision'] === 'approved') {
            $type = $leave->leaveType;
            if ($type) {
                $bal = $this->balances->balance($this->companyId(), (int) $leave->user_id, $type, $leave->start_date, $leave->id);
                if (!$bal['unlimited'] && (float) $leave->days > $bal['available'] + 0.001) {
                    throw ValidationException::withMessages(['decision' => "Only {$bal['available']} day(s) of {$type->name} available — this request is for {$leave->days}. Reject it or ask for a shorter leave."]);
                }
            }
        }
        $leave->update([
            'status'      => $data['decision'],
            'reviewed_by' => auth()->id(),
            'reviewed_at' => now(),
            'review_note' => $data['note'] ?? null,
        ]);

        if ($data['decision'] === 'approved') {
            $this->applyToAttendance($leave);
            $this->afterApproval($leave);
            $this->handOverIfAway($leave);
        } else {
            $this->clearFromAttendance($leave);
        }

        return response()->json(['data' => $leave->fresh()->load('leaveType', 'reviewer:id,name')]);
    }

    // ── Team leave calendar ───────────────────────────────────────────────

    /**
     * GET /hr/leave/calendar?month=YYYY-MM — everyone's approved (and waiting) leave overlapping the month, plus the company holidays.
     * Any staff member can see who is away; the leave type is shown to approvers only ("On leave" to everyone else) and the reason never.
     */
    public function calendar(Request $request): JsonResponse
    {
        $cid = $this->companyId();
        $m = preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', (string) $request->query('month')) ? (string) $request->query('month') : now()->format('Y-m');
        $from = Carbon::createFromFormat('!Y-m', $m)->startOfMonth(); $to = $from->copy()->endOfMonth();
        $full = $this->canApprove();

        $leaves = HrLeaveRequest::where('company_id', $cid)->whereIn('status', ['approved', 'pending'])
            ->whereDate('start_date', '<=', $to)->whereDate('end_date', '>=', $from)
            ->with(['user:id,name,department', 'leaveType:id,name,color'])->orderBy('start_date')->get()
            ->map(fn ($l) => [
                'id' => $l->id, 'user_id' => $l->user_id, 'name' => $l->user?->name, 'department' => $l->user?->department,
                'start_date' => $l->start_date->toDateString(), 'end_date' => $l->end_date->toDateString(), 'days' => (float) $l->days, 'status' => $l->status,
                'half_day' => (bool) $l->half_day, 'half_day_session' => $l->half_day_session,
                'type' => $full ? $l->leaveType?->name : 'Leave', 'color' => $full ? ($l->leaveType?->color ?? 'info') : 'info',
            ])->values();
        $holidays = \App\Models\CompanyHoliday::where('company_id', $cid)->whereBetween('date', [$from->toDateString(), $to->toDateString()])->orderBy('date')->get(['date', 'name'])
            ->map(fn ($h) => ['date' => $h->date->toDateString(), 'name' => $h->name])->values();

        return response()->json(['month' => $m, 'leaves' => $leaves, 'holidays' => $holidays, 'can_see_types' => $full]);
    }

    // ── Comp-off ──────────────────────────────────────────────────────────

    /** GET /hr/comp-off?scope=mine|team&status= */
    public function compOffs(Request $request): JsonResponse
    {
        $team = $request->query('scope') === 'team' && $this->canApprove();
        $rows = HrCompOff::where('company_id', $this->companyId())->with('user:id,name')
            ->when(!$team, fn ($q) => $q->where('user_id', auth()->id()))
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->string('status')))
            ->orderByDesc('worked_on')->limit(200)->get();
        return response()->json(['data' => $rows]);
    }

    /** POST /hr/comp-off { worked_on, days (0.5|1), reason } — claim a day off in lieu of working a weekly off or a holiday. */
    public function requestCompOff(Request $request): JsonResponse
    {
        $d = $request->validate(['worked_on' => 'required|date|before_or_equal:today|after_or_equal:' . now()->subDays(60)->toDateString(), 'days' => 'required|in:0.5,1', 'reason' => 'nullable|string|max:255'],
            ['worked_on.after_or_equal' => 'A comp-off can be claimed within 60 days of the day worked.']);
        $cid = $this->companyId(); $uid = (int) auth()->id();
        $day = Carbon::parse($d['worked_on'])->startOfDay();

        $profile = $this->svc->profileFor($cid, $uid);
        if ($this->svc->isWorkingDay($profile, $day) && !$this->svc->isHoliday($cid, $day)) {
            throw ValidationException::withMessages(['worked_on' => 'That was a normal working day — comp-off is for working a weekly off or a holiday.']);
        }
        $worked = HrAttendance::where('company_id', $cid)->where('user_id', $uid)->whereDate('work_date', $day)->whereNotNull('clock_in_at')->exists();
        if (!$worked) {
            throw ValidationException::withMessages(['worked_on' => 'There is no attendance for you on that day — clock in on the day you work, or ask HR to correct it.']);
        }
        if (HrCompOff::where('user_id', $uid)->whereDate('worked_on', $day)->exists()) {
            throw ValidationException::withMessages(['worked_on' => 'You have already claimed a comp-off for that day.']);
        }
        $co = HrCompOff::create(['company_id' => $cid, 'user_id' => $uid, 'worked_on' => $day->toDateString(), 'days' => (float) $d['days'], 'status' => 'pending', 'reason' => $d['reason'] ?? null]);
        $this->balances->compOffType($cid);   // make sure the "Comp Off" leave type exists for when it is approved
        return response()->json(['data' => $co, 'message' => 'Comp-off requested.'], 201);
    }

    /** POST /hr/comp-off/{id}/review { decision, note } */
    public function reviewCompOff(Request $request, int $id): JsonResponse
    {
        abort_unless($this->canApprove(), 403, 'No leave-approval permission.');
        $d = $request->validate(['decision' => 'required|in:approved,rejected', 'note' => 'nullable|string|max:255']);
        $co = HrCompOff::where('company_id', $this->companyId())->findOrFail($id);
        if ($co->status !== 'pending') { throw ValidationException::withMessages(['decision' => "This request is already {$co->status}."]); }
        $type = $this->balances->compOffType($this->companyId());
        $co->update(['status' => $d['decision'], 'reviewed_by' => auth()->id(), 'reviewed_at' => now(), 'review_note' => $d['note'] ?? null,
            'expires_on' => $d['decision'] === 'approved' ? $co->worked_on->copy()->addDays((int) ($type->comp_off_valid_days ?: 60))->toDateString() : null]);
        return response()->json(['data' => $co->fresh('user:id,name')]);
    }

    // ── Leave encashment ──────────────────────────────────────────────────

    /** GET /hr/leave/encashments?scope=mine|team&status= */
    public function encashments(Request $request): JsonResponse
    {
        $team = $request->query('scope') === 'team' && $this->canApprove();
        $rows = HrLeaveEncashment::where('company_id', $this->companyId())->with(['user:id,name', 'leaveType:id,name'])
            ->when(!$team, fn ($q) => $q->where('user_id', auth()->id()))
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->string('status')))
            ->orderByDesc('id')->limit(200)->get();
        return response()->json(['data' => $rows]);
    }

    /** POST /hr/leave/encashments { leave_type_id, days } — ask to be paid for unused days of an encashable leave type. */
    public function requestEncashment(Request $request): JsonResponse
    {
        $d = $request->validate(['leave_type_id' => ['required', Rule::exists('hr_leave_types', 'id')->where('company_id', $this->companyId())], 'days' => ['required', 'numeric', 'min:0.5', 'max:365']]);
        $type = HrLeaveType::where('company_id', $this->companyId())->findOrFail($d['leave_type_id']);
        if (!$type->encashable) { throw ValidationException::withMessages(['leave_type_id' => "{$type->name} cannot be encashed."]); }
        $days = round((float) $d['days'] * 2) / 2;
        $bal = $this->balances->balance($this->companyId(), (int) auth()->id(), $type);
        if ($bal['unlimited'] || $days > $bal['available'] + 0.001) {
            throw ValidationException::withMessages(['days' => 'You have ' . ($bal['available'] ?? 0) . " day(s) of {$type->name} available to encash."]);
        }
        $row = HrLeaveEncashment::create(['company_id' => $this->companyId(), 'user_id' => auth()->id(), 'leave_type_id' => $type->id, 'year' => now()->year, 'days' => $days, 'status' => 'pending']);
        return response()->json(['data' => $row, 'message' => 'Encashment requested.'], 201);
    }

    /** POST /hr/leave/encashments/{id}/review { decision, note } — approving fixes the amount (days × the day rate) and adds it to the next payroll. */
    public function reviewEncashment(Request $request, int $id): JsonResponse
    {
        abort_unless($this->canApprove(), 403, 'No leave-approval permission.');
        $d = $request->validate(['decision' => 'required|in:approved,rejected', 'note' => 'nullable|string|max:255']);
        $row = HrLeaveEncashment::where('company_id', $this->companyId())->findOrFail($id);
        if ($row->status !== 'pending') { throw ValidationException::withMessages(['decision' => "This request is already {$row->status}."]); }

        $amount = null;
        if ($d['decision'] === 'approved') {
            $profile = $this->svc->profileFor($this->companyId(), (int) $row->user_id);
            $salary = app(\App\Modules\Hr\Support\StaffCompensation::class)->salaryFor($profile, now()->startOfMonth())['monthly_salary'] ?? null;
            if (!$salary || $salary <= 0) { throw ValidationException::withMessages(['decision' => 'This person has no monthly salary in HR — set it under Staff Setup first, so the day rate is known.']); }
            $wd = max(1, (int) HrSetting::forCompany($this->companyId())->payroll_working_days);
            $amount = round($salary / $wd * (float) $row->days, 2);
        }
        $row->update(['status' => $d['decision'], 'amount' => $amount, 'reviewed_by' => auth()->id(), 'reviewed_at' => now(), 'review_note' => $d['note'] ?? null]);
        return response()->json(['data' => $row->fresh(['user:id,name', 'leaveType:id,name'])]);
    }

    // ── helpers ────────────────────────────────────────────────────────────

    /** Mark each day of the leave as on_leave in hr_attendance. */
    /** An approved leave can continue an existing cover (extend it) or put a person who is covering someone out of reach (hand their covers on). Never blocks the approval. */
    private function afterApproval(HrLeaveRequest $leave): void
    {
        try {
            $svc = app(\App\Modules\Lead\Services\LeadHandoverService::class);
            if (!$leave->half_day) { $svc->extendForLeave((int) $leave->company_id, (int) $leave->user_id, $leave->start_date, $leave->end_date, (int) auth()->id()); }
            $svc->handOnUnavailableCovers((int) $leave->company_id, null, (int) auth()->id());
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Cover update after leave approval failed: ' . $e->getMessage(), ['leave' => $leave->id]);
        }
    }

    /** When the company hands leads over on leave, do it the moment leave covering today is approved (the hourly job covers the rest). */
    private function handOverIfAway(HrLeaveRequest $leave): void
    {
        try {
            if ($leave->half_day || !$leave->start_date->lte(today()) || !$leave->end_date->gte(today())) { return; }
            if (!HrSetting::forCompany((int) $leave->company_id)->auto_handover_on_leave) { return; }
            if (app(\App\Modules\Lead\Services\LeadHandoverService::class)->coverIfConfigured((int) $leave->company_id, (int) $leave->user_id, (int) auth()->id())) { return; }
            app(\App\Services\LeadAssignment\LeadHandoverService::class)->handOver((int) $leave->company_id, (int) $leave->user_id, 'on leave', (int) auth()->id());
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Lead hand-over on leave failed: ' . $e->getMessage(), ['leave' => $leave->id]);
        }
    }

    private function applyToAttendance(HrLeaveRequest $leave): void
    {
        $profile = $this->svc->profileFor((int) $leave->company_id, (int) $leave->user_id);
        for ($d = $leave->start_date->copy(); $d->lte($leave->end_date); $d->addDay()) {
            if (!$this->svc->isWorkingDay($profile, $d) || $this->svc->isHoliday((int) $leave->company_id, $d)) { continue; }   // a weekly off / holiday is not an "on leave" day
            $att = HrAttendance::firstOrNew([
                'company_id' => $leave->company_id,
                'user_id'    => $leave->user_id,
                'work_date'  => $d->toDateString(),
            ]);
            if ($att->clock_in_at) {
                continue; // already worked that day — leave the record alone
            }
            $att->fill([
                'status'       => $leave->half_day ? 'half_day' : 'on_leave',
                'note_color'   => $leave->leaveType->color ?? 'info',
                'note_message' => 'On leave: ' . $leave->leaveType->name . ($leave->half_day ? ($leave->half_day_session === 'second_half' ? ' (second half)' : ' (first half)') : ''),
            ])->save();
        }
    }

    private function clearFromAttendance(HrLeaveRequest $leave): void
    {
        HrAttendance::where('company_id', $leave->company_id)
            ->where('user_id', $leave->user_id)
            ->whereBetween('work_date', [$leave->start_date, $leave->end_date])
            ->whereIn('status', ['on_leave', 'half_day'])
            ->whereNull('clock_in_at')
            ->update(['status' => 'absent', 'note_color' => null, 'note_message' => null]);
    }
}
