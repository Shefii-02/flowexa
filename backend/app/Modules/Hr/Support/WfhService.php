<?php

namespace App\Modules\Hr\Support;

use App\Modules\Hr\Models\HrWfhDate;
use App\Modules\Hr\Models\HrWfhRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * Work-from-home requests. A person picks several dates and sends them for approval as one request; HR sets how many days a month each person may take
 * (null = no limit, 0 = not offered). Waiting and approved days use the quota, rejected and cancelled ones give it back. An approved day means
 * "home": clock-in on that day defaults to work-from-home, so the office-radius check does not apply (see AttendanceController).
 */
class WfhService
{
    public const MAX_DATES = 62;
    private const LIVE = ['pending', 'approved'];

    /** @return string[] the dates as sorted, unique Y-m-d strings; throws when there is none, one is not a date, one is in the past, or there are too many */
    public function normalise(array $dates, ?Carbon $today = null): array
    {
        $today = ($today ?? now())->copy()->startOfDay();
        $out = [];
        foreach ($dates as $d) {
            $s = trim((string) $d);
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $s) || !Carbon::hasFormat($s, 'Y-m-d') || Carbon::createFromFormat('!Y-m-d', $s)->format('Y-m-d') !== $s) {
                $this->fail('One of the dates is not a valid date.');
            }
            $out[$s] = true;
        }
        $out = array_keys($out);
        sort($out);
        if (!$out) { $this->fail('Choose at least one date.'); }
        if (count($out) > self::MAX_DATES) { $this->fail('You can request at most ' . self::MAX_DATES . ' days at a time.'); }
        if ($out[0] < $today->toDateString()) { $this->fail('You can not request a date in the past (' . Carbon::parse($out[0])->format('j M Y') . ').'); }

        return $out;
    }

    /** Days a month per person; null = no limit. */
    public function limit(int $companyId): ?int
    {
        $v = DB::table('hr_settings')->where('company_id', $companyId)->value('wfh_days_per_month');

        return $v === null ? null : (int) $v;
    }

    /** Days this person has waiting or approved in $month ('YYYY-MM'); $approvedOnly counts approved ones alone. */
    public function usage(int $companyId, int $userId, string $month, ?int $exceptRequestId = null, bool $approvedOnly = false): int
    {
        $from = Carbon::createFromFormat('!Y-m', $month)->startOfMonth();

        return HrWfhDate::where('company_id', $companyId)->where('user_id', $userId)
            ->whereIn('status', $approvedOnly ? ['approved'] : self::LIVE)
            ->whereBetween('date', [$from->toDateString(), $from->copy()->endOfMonth()->toDateString()])
            ->when($exceptRequestId, fn ($q) => $q->where('request_id', '!=', $exceptRequestId))->count();
    }

    /** @return array{limit:?int,used:int,remaining:?int,month:string} */
    public function summary(int $companyId, int $userId, string $month): array
    {
        $limit = $this->limit($companyId);
        $used = $this->usage($companyId, $userId, $month);

        return ['limit' => $limit, 'used' => $used, 'remaining' => $limit === null ? null : max(0, $limit - $used), 'month' => $month];
    }

    public function request(int $companyId, int $userId, array $dates, ?string $reason, ?Carbon $today = null): HrWfhRequest
    {
        $dates = $this->normalise($dates, $today);
        $limit = $this->limit($companyId);
        if ($limit === 0) { $this->fail('Work from home is not allowed in your company right now.'); }

        $taken = HrWfhDate::where('company_id', $companyId)->where('user_id', $userId)->whereIn('status', self::LIVE)->whereIn('date', $dates)->pluck('date');
        if ($taken->isNotEmpty()) {
            $this->fail('You already have a work-from-home request for ' . $taken->map(fn ($d) => Carbon::parse($d)->format('j M'))->implode(', ') . '.');
        }
        if (Schema::hasTable('hr_leave_requests')) {
            foreach ($dates as $d) {
                $leave = DB::table('hr_leave_requests')->where('company_id', $companyId)->where('user_id', $userId)->whereIn('status', self::LIVE)
                    ->whereDate('start_date', '<=', $d)->whereDate('end_date', '>=', $d)->exists();
                if ($leave) { $this->fail(Carbon::parse($d)->format('j M') . ' is already a day of leave — pick another date.'); }
            }
        }
        if ($limit !== null) {
            foreach ($this->byMonth($dates) as $month => $n) {
                $left = max(0, $limit - $this->usage($companyId, $userId, $month));
                if ($n > $left) { $this->fail($this->overMessage($month, $limit, $left, $n)); }
            }
        }

        return DB::transaction(function () use ($companyId, $userId, $dates, $reason) {
            $r = HrWfhRequest::create(['company_id' => $companyId, 'user_id' => $userId, 'status' => 'pending', 'reason' => $reason ? mb_substr(trim($reason), 0, 500) : null]);
            foreach ($dates as $d) { HrWfhDate::create(['request_id' => $r->id, 'company_id' => $companyId, 'user_id' => $userId, 'date' => $d, 'status' => 'pending']); }

            return $r->load('dates');
        });
    }

    /** Approve or reject a waiting request. Rejecting is always possible; approving must not take a month past the current limit. */
    public function review(HrWfhRequest $r, string $decision, ?string $note, int $reviewerId): HrWfhRequest
    {
        if ($r->status !== 'pending') { $this->fail("This request is already {$r->status}."); }
        if (!in_array($decision, ['approved', 'rejected'], true)) { $this->fail('Choose approve or reject.'); }
        if ($decision === 'approved' && ($limit = $this->limit((int) $r->company_id)) !== null) {
            $dates = $r->dates()->pluck('date')->map(fn ($d) => Carbon::parse($d)->toDateString())->all();
            foreach ($this->byMonth($dates) as $month => $n) {
                $approved = $this->usage((int) $r->company_id, (int) $r->user_id, $month, (int) $r->id, true);
                if ($approved + $n > $limit) {
                    $this->fail('Approving this would take ' . Carbon::createFromFormat('!Y-m', $month)->format('F Y') . " over the limit of {$limit} work-from-home day(s) a month ({$approved} already approved).");
                }
            }
        }
        DB::transaction(function () use ($r, $decision, $note, $reviewerId) {
            $r->update(['status' => $decision, 'reviewed_by' => $reviewerId, 'reviewed_at' => now(), 'review_note' => $note ? mb_substr(trim($note), 0, 500) : null]);
            HrWfhDate::where('request_id', $r->id)->update(['status' => $decision]);
        });

        return $r->fresh()->load('dates');
    }

    /** Your own waiting request, or an approved one that has not started. */
    public function cancel(HrWfhRequest $r, int $userId, ?Carbon $today = null): HrWfhRequest
    {
        if ((int) $r->user_id !== $userId) { $this->fail('You can only cancel your own request.'); }
        if (!in_array($r->status, self::LIVE, true)) { $this->fail("This request is already {$r->status}."); }
        $first = Carbon::parse((string) $r->dates()->min('date'));
        if ($r->status === 'approved' && $first->lte(($today ?? now())->copy()->startOfDay())) { $this->fail('This request has already started, so it can not be cancelled.'); }
        DB::transaction(function () use ($r) {
            $r->update(['status' => 'cancelled']);
            HrWfhDate::where('request_id', $r->id)->update(['status' => 'cancelled']);
        });

        return $r->fresh()->load('dates');
    }

    public function isApprovedDay(int $companyId, int $userId, Carbon $date): bool
    {
        return HrWfhDate::where('company_id', $companyId)->where('user_id', $userId)->where('status', 'approved')->whereDate('date', $date->toDateString())->exists();
    }

    /**
     * Office (wfo) or home (wfh) for a day's attendance. An explicit choice wins, then the mode the day already has, then an APPROVED work-from-home day
     * (so the office-radius check does not apply), then the person's usual mode.
     */
    public function workMode(int $companyId, int $userId, Carbon $date, ?string $requested, ?string $existing, string $profileMode): string
    {
        return $requested ?: ($existing ?: ($this->isApprovedDay($companyId, $userId, $date) ? 'wfh' : $profileMode));
    }

    /** @return array<string,int> 'YYYY-MM' => how many of the dates fall in it */
    private function byMonth(array $dates): array
    {
        $m = [];
        foreach ($dates as $d) { $k = substr($d, 0, 7); $m[$k] = ($m[$k] ?? 0) + 1; }

        return $m;
    }

    private function overMessage(string $month, int $limit, int $left, int $asked): string
    {
        $name = Carbon::createFromFormat('!Y-m', $month)->format('F Y');

        return $left === 0
            ? "No work-from-home days left for {$name} (limit {$limit} a month) — you asked for {$asked}."
            : "Only {$left} " . ($left === 1 ? 'day' : 'days') . " left for {$name} (limit {$limit} a month) — you asked for {$asked}.";
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['dates' => [$message]]);
    }
}
