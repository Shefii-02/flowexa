<?php

namespace App\Http\Controllers\Admin;

use App\Models\User;
use App\Models\UserDevice;
use App\Support\AuditLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Sign-in history, signed-in browsers / phones, and "log out everywhere". */
class LoginActivityController extends AdminController
{
    /** GET /admin/login-activity?success=0|1&user_id=&from=&to= — newest first. */
    public function index(Request $r): JsonResponse
    {
        $this->admin(); $cid = $this->cid();
        $q = DB::table('login_events as e')->leftJoin('users as u', 'u.id', '=', 'e.user_id')->where('e.company_id', $cid)
            ->when($r->filled('success'), fn ($x) => $x->where('e.success', $r->boolean('success')))
            ->when($r->filled('user_id'), fn ($x) => $x->where('e.user_id', $r->integer('user_id')))
            ->when($r->filled('from'), fn ($x) => $x->whereDate('e.created_at', '>=', $r->date('from')))
            ->when($r->filled('to'), fn ($x) => $x->whereDate('e.created_at', '<=', $r->date('to')))->orderByDesc('e.id');
        $page = $q->paginate(min(max((int) $r->integer('per_page', 30), 1), 200), ['e.id', 'e.email', 'e.success', 'e.channel', 'e.reason', 'e.ip', 'e.user_agent', 'e.created_at', 'u.name as user']);
        return response()->json(['data' => $page->items(), 'total' => $page->total(), 'last_page' => $page->lastPage()]);
    }

    /** GET /admin/sessions — every signed-in browser and phone that has not been signed out. */
    public function sessions(): JsonResponse
    {
        $this->admin();
        $rows = UserDevice::where('company_id', $this->cid())->whereNull('revoked_at')->with('user:id,name')->orderByDesc('last_active_at')->limit(300)->get()
            ->map(fn ($d) => ['id' => $d->id, 'user_id' => $d->user_id, 'user' => $d->user?->name, 'device' => $d->device_name ?: $d->user_agent, 'platform' => $d->platform, 'ip' => $d->ip, 'last_active_at' => $d->last_active_at]);
        return response()->json(['data' => $rows]);
    }

    /** POST /admin/sessions/{id}/revoke — sign out one browser or phone. */
    public function revoke(int $id): JsonResponse
    {
        $a = $this->admin();
        $d = UserDevice::where('company_id', $this->cid())->whereNull('revoked_at')->findOrFail($id);
        $d->update(['revoked_at' => now(), 'revoked_by' => $a->id]);
        AuditLog::record('security', 'signed_out', 'Signed a device out: ' . ($d->user?->name ?? "user #{$d->user_id}") . ' · ' . ($d->device_name ?: 'device'), ['user_id' => $d->user_id]);
        return response()->json(['message' => 'Signed out.']);
    }

    /** POST /admin/users/{id}/logout-all — end every session of a person: all their tokens stop working and their devices are released. */
    public function logoutAll(int $id): JsonResponse
    {
        $a = $this->admin();
        $u = User::where('company_id', $this->cid())->findOrFail($id);
        $u->forceFill(['sessions_revoked_at' => now()])->save();
        UserDevice::where('user_id', $u->id)->whereNull('revoked_at')->update(['revoked_at' => now(), 'revoked_by' => $a->id]);
        AuditLog::record('security', 'signed_out', "Signed {$u->name} out of every device", ['user_id' => $u->id]);
        return response()->json(['message' => "{$u->name} was signed out everywhere."]);
    }
}
