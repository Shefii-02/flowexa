<?php

namespace App\Modules\Accounts\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Accounts\Support\AccountsService;
use App\Modules\Accounts\Support\GstCalendar;
use App\Support\AuditLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** The GST returns calendar: the schedule (your due days and any extension), mark a return filed (ARN), and optionally close the books up to the filed period. */
class GstFilingController extends Controller
{
    public function __construct(private readonly AccountsService $acc, private readonly GstCalendar $cal) {}

    private function cid(): int { return (int) auth()->user()->company_id; }

    public function calendar(): JsonResponse
    {
        $cid = $this->cid(); $s = $this->acc->settings($cid);
        $items = $this->cal->items($cid);
        return response()->json(['settings' => ['gst_filing' => $s->gst_filing, 'gstr1_due_day' => $this->cal->dueDay($s, 'GSTR-1'), 'gstr3b_due_day' => $this->cal->dueDay($s, 'GSTR-3B'), 'gst_lock_on_filing' => (bool) $s->gst_lock_on_filing, 'registered' => (bool) $s->gst_registered,
            'locked_until' => $s->locked_until?->toDateString()], 'items' => $items, 'next' => $this->cal->next($items)]);
    }

    /** POST { return, period, filed_on, arn? } — mark filed. With "close the books when GSTR-3B is filed" on, the books are locked up to the end of that period. */
    public function file(Request $r): JsonResponse
    {
        $cid = $this->cid();
        $d = $r->validate(['return' => 'required|in:GSTR-1,GSTR-3B', 'period' => ['required', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'], 'filed_on' => 'required|date|before_or_equal:today', 'arn' => 'nullable|string|max:40']);
        DB::table('acc_gst_filings')->updateOrInsert(['company_id' => $cid, 'return' => $d['return'], 'period' => $d['period']],
            ['filed_on' => $d['filed_on'], 'arn' => $d['arn'] ?? null, 'filed_by' => auth()->id(), 'updated_at' => now(), 'created_at' => now()]);
        $s = $this->acc->settings($cid); $locked = null;
        if ($d['return'] === 'GSTR-3B' && $s->gst_lock_on_filing) {
            $end = GstCalendar::periodEnd($d['period']);
            if (!$s->locked_until || $end->gt($s->locked_until)) { $s->update(['locked_until' => $end->toDateString()]); $locked = $end->toDateString(); }
        }
        AuditLog::record('accounts', 'filed', "{$d['return']} for {$d['period']} marked filed" . ($locked ? " — books closed up to {$locked}" : ''), $d + ['locked_until' => $locked]);
        return response()->json(['message' => "{$d['return']} for {$d['period']} marked as filed." . ($locked ? ' The books are closed up to ' . date('d M Y', strtotime($locked)) . '.' : ''), 'locked_until' => $locked]);
    }

    /** DELETE — take a "filed" mark back (the books stay closed; reopen the period under Year-end if you need to post in it). */
    public function unfile(int $id): JsonResponse
    {
        $f = DB::table('acc_gst_filings')->where('company_id', $this->cid())->where('id', $id)->first();
        abort_unless($f, 404);
        DB::table('acc_gst_filings')->where('id', $id)->update(['filed_on' => null, 'arn' => null, 'updated_at' => now()]);
        AuditLog::record('accounts', 'updated', "{$f->return} for {$f->period} marked not filed");
        return response()->json(['message' => 'Marked as not filed. The books stay closed up to the filed period.']);
    }

    /** POST { return, period, due_date } — a government extension for one return (blank due_date goes back to the standard day). */
    public function extend(Request $r): JsonResponse
    {
        $cid = $this->cid();
        $d = $r->validate(['return' => 'required|in:GSTR-1,GSTR-3B', 'period' => ['required', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'], 'due_date' => 'nullable|date']);
        DB::table('acc_gst_filings')->updateOrInsert(['company_id' => $cid, 'return' => $d['return'], 'period' => $d['period']], ['due_date_override' => $d['due_date'] ?? null, 'updated_at' => now(), 'created_at' => now()]);
        AuditLog::record('accounts', 'updated', "{$d['return']} due date for {$d['period']} " . (!empty($d['due_date']) ? 'extended to ' . $d['due_date'] : 'reset to the standard day'));
        return response()->json(['message' => !empty($d['due_date']) ? 'Due date updated.' : 'Back to the standard due date.']);
    }
}
