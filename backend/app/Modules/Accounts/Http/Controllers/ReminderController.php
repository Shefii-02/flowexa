<?php

namespace App\Modules\Accounts\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Accounts\Support\AccountsService;
use App\Modules\Accounts\Support\PaymentService;
use App\Support\AuditLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Payment reminders with approval. "Suggest" drafts one reminder per customer who has overdue invoices (not reminded in the last 7 days); NOTHING is sent until a person reads it,
 * optionally edits it, and approves it. An approved WhatsApp reminder comes with a ready link to send it from your own WhatsApp; mark it sent afterwards.
 */
class ReminderController extends Controller
{
    public function __construct(private readonly PaymentService $payments, private readonly AccountsService $svc) {}

    private function cid(): int { return (int) auth()->user()->company_id; }

    private static function waLink(?string $phone, string $text): ?string
    {
        $d = preg_replace('/\D/', '', (string) $phone);
        if (strlen($d) === 10) { $d = '91' . $d; }
        return strlen($d) >= 11 ? 'https://wa.me/' . $d . '?text=' . rawurlencode($text) : null;
    }

    public function index(Request $r): JsonResponse
    {
        $rows = DB::table('acc_reminders as m')->join('acc_ledgers as p', 'p.id', '=', 'm.party_ledger_id')->where('m.company_id', $this->cid())
            ->when($r->filled('status'), fn ($q) => $q->where('m.status', $r->query('status')), fn ($q) => $q->whereIn('m.status', ['pending', 'approved']))->orderByDesc('m.id')->limit(200)->get(['m.*', 'p.name as party', 'p.phone'])
            ->map(fn ($m) => (array) $m + ['whatsapp_url' => $m->status === 'approved' ? self::waLink($m->phone, $m->message) : null]);
        return response()->json(['data' => $rows]);
    }

    /** POST /reminders/suggest — draft reminders for overdue customers. Returns how many were drafted. */
    public function suggest(): JsonResponse
    {
        $cid = $this->cid();
        $company = $this->svc->settings($cid)->legal_name ?: (auth()->user()->company->name ?? 'us');
        $docs = collect($this->payments->documents($cid, 'receivable', ['status' => 'open'])['rows'])->where('days_overdue', '>', 0)->groupBy('party_id');
        $made = 0;
        foreach ($docs as $partyId => $list) {
            $recent = DB::table('acc_reminders')->where('company_id', $cid)->where('party_ledger_id', $partyId)->where(fn ($q) => $q->whereIn('status', ['pending', 'approved'])->orWhere('sent_at', '>=', now()->subDays(7)))->exists();
            if ($recent) { continue; }
            $name = $list->first()['party']; $total = round($list->sum('outstanding'), 2);
            $lines = $list->sortByDesc('days_overdue')->take(6)->map(fn ($d) => "• {$d['number']} — ₹" . number_format($d['outstanding'], 2) . ' (due ' . date('d M', strtotime($d['due_date'])) . ", {$d['days_overdue']} days overdue)")->implode("\n");
            $msg = "Dear {$name},\n\nA gentle reminder that " . ($list->count() === 1 ? 'an invoice' : $list->count() . ' invoices') . " totalling ₹" . number_format($total, 2) . " " . ($list->count() === 1 ? 'is' : 'are') . " overdue:\n{$lines}\n\nKindly arrange the payment at your earliest, or let us know if you have already paid.\n\nThank you,\n{$company}";
            DB::table('acc_reminders')->insert(['company_id' => $cid, 'party_ledger_id' => $partyId, 'voucher_id' => $list->first()['voucher_id'], 'channel' => 'whatsapp', 'message' => $msg, 'status' => 'pending', 'suggested_on' => today(), 'created_at' => now(), 'updated_at' => now()]);
            $made++;
        }
        return response()->json(['drafted' => $made, 'message' => $made ? "{$made} reminder(s) drafted — review and approve each one." : 'No overdue customer needs a reminder right now.']);
    }

    public function update(Request $r, int $id): JsonResponse
    {
        $m = DB::table('acc_reminders')->where('company_id', $this->cid())->where('id', $id)->first(); abort_unless($m, 404);
        abort_unless($m->status === 'pending', 422, 'Only a pending reminder can be edited.');
        DB::table('acc_reminders')->where('id', $id)->update(['message' => $r->validate(['message' => 'required|string|max:2000'])['message'], 'updated_at' => now()]);
        return response()->json(['message' => 'Updated.']);
    }

    public function act(int $id, string $action): JsonResponse
    {
        $m = DB::table('acc_reminders')->where('company_id', $this->cid())->where('id', $id)->first(); abort_unless($m, 404);
        abort_unless(in_array($action, ['approve', 'sent', 'skip'], true), 404);
        if ($action === 'approve') { abort_unless($m->status === 'pending', 422, 'Already handled.'); DB::table('acc_reminders')->where('id', $id)->update(['status' => 'approved', 'approved_by' => auth()->id(), 'approved_at' => now(), 'updated_at' => now()]); }
        elseif ($action === 'sent') { abort_unless($m->status === 'approved', 422, 'Approve it first.'); DB::table('acc_reminders')->where('id', $id)->update(['status' => 'sent', 'sent_at' => now(), 'updated_at' => now()]); }
        else { DB::table('acc_reminders')->where('id', $id)->update(['status' => 'skipped', 'updated_at' => now()]); }
        if ($action === 'approve') { AuditLog::record('accounts', 'approved', 'Payment reminder approved', ['reminder_id' => $id]); }
        $phone = DB::table('acc_ledgers')->where('id', $m->party_ledger_id)->value('phone');
        return response()->json(['whatsapp_url' => $action === 'approve' ? self::waLink($phone, $m->message) : null, 'message' => ['approve' => 'Approved — send it from WhatsApp, then mark it sent.', 'sent' => 'Marked as sent.', 'skip' => 'Skipped.'][$action]]);
    }
}
