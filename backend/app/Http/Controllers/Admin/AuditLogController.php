<?php

namespace App\Http\Controllers\Admin;

use App\Support\AuditLog;
use App\Support\XlsxWriter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** GET /admin/audit-log — the company audit trail, filterable by person, module, date and text; /export downloads the same filter as Excel. */
class AuditLogController extends AdminController
{
    private function query(Request $r, int $cid)
    {
        return DB::table('audit_logs as a')->leftJoin('users as u', 'u.id', '=', 'a.user_id')->where('a.company_id', $cid)
            ->when($r->filled('user_id'), fn ($q) => $q->where('a.user_id', $r->integer('user_id')))
            ->when($r->filled('module'), fn ($q) => $q->where('a.module', $r->string('module')))
            ->when($r->filled('from'), fn ($q) => $q->whereDate('a.created_at', '>=', $r->date('from')))
            ->when($r->filled('to'), fn ($q) => $q->whereDate('a.created_at', '<=', $r->date('to')))
            ->when($r->filled('search'), fn ($q) => $q->where('a.summary', 'like', '%' . $r->string('search') . '%'))
            ->orderByDesc('a.id');
    }

    public function index(Request $r): JsonResponse
    {
        $this->admin(); $cid = $this->cid();
        $page = $this->query($r, $cid)->paginate(min(max((int) $r->integer('per_page', 30), 1), 200), ['a.id', 'a.module', 'a.action', 'a.summary', 'a.meta', 'a.ip', 'a.created_at', 'u.name as user']);
        return response()->json([
            'data' => collect($page->items())->map(fn ($x) => (array) $x + ['meta' => $x->meta ? json_decode($x->meta, true) : null]), 'total' => $page->total(), 'last_page' => $page->lastPage(),
            'modules' => DB::table('audit_logs')->where('company_id', $cid)->distinct()->orderBy('module')->pluck('module'),
            'users' => DB::table('users')->where('company_id', $cid)->orderBy('name')->get(['id', 'name']),
        ]);
    }

    public function export(Request $r)
    {
        $this->admin(); $cid = $this->cid();
        $rows = [['When', 'Who', 'Module', 'Action', 'What', 'IP']];
        foreach ($this->query($r, $cid)->limit(20000)->get(['a.created_at', 'u.name as user', 'a.module', 'a.action', 'a.summary', 'a.ip']) as $x) { $rows[] = [$x->created_at, $x->user ?? 'System', $x->module, $x->action, $x->summary, $x->ip]; }
        AuditLog::record('data', 'exported', 'Audit log exported', ['rows' => count($rows) - 1]);
        return XlsxWriter::make()->sheet('Audit log', $rows, ['widths' => [20, 22, 14, 12, 70, 16], 'freeze' => [1, 0]])->download('audit-log-' . now()->format('Y-m-d') . '.xlsx');
    }
}
