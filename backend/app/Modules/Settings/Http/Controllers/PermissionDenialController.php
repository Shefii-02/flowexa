<?php

namespace App\Modules\Settings\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\PermissionDenial;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Settings → Access denied — for the company owner / company admin only. Lists the 403s the company's staff hit (url, what was missing,
 * how to fix it, when), lets the admin mark them solved / pending and delete many at once. Limited to the signed-in user's own company.
 */
class PermissionDenialController extends Controller
{
    private function scope()
    {
        $u = auth()->user();
        abort_unless($u->company_id && ($u->isOwner() || in_array('company_admin', $u->accessSectionKeys(), true)), 403, 'Only the company owner or a company admin can see this.');

        return PermissionDenial::where('company_id', $u->company_id);
    }

    public function index(Request $request): JsonResponse
    {
        $q = $this->scope();
        if (in_array($request->query('status'), ['pending', 'solved'], true)) { $q->where('status', $request->query('status')); }
        if ($s = trim((string) $request->query('search', ''))) {
            $q->where(fn ($w) => $w->where('path', 'like', "%{$s}%")->orWhere('required_permission', 'like', "%{$s}%")
                ->orWhereHas('user', fn ($u) => $u->where('name', 'like', "%{$s}%")->orWhere('email', 'like', "%{$s}%")));
        }

        $rows = $q->with('user:id,name,email')->orderByDesc('last_at')->paginate(min((int) $request->query('per_page', 25), 100));

        return response()->json([
            'data' => $rows->getCollection()->map(fn ($r) => [
                'id' => $r->id, 'user' => $r->user?->name ?? 'Deleted user', 'email' => $r->user?->email, 'role' => $r->actor_role,
                'method' => $r->method, 'url' => $r->path, 'client' => $r->client, 'message' => $r->message,
                'required_permission' => $r->required_permission, 'solution' => $r->solution, 'hits' => $r->hits,
                'status' => $r->status, 'at' => $r->last_at?->toIso8601String(), 'first_at' => $r->created_at?->toIso8601String(),
                'solved_at' => $r->solved_at?->toIso8601String(),
            ]),
            'meta' => ['total' => $rows->total(), 'current_page' => $rows->currentPage(), 'last_page' => $rows->lastPage()],
            'pending' => (clone $this->scope())->where('status', 'pending')->count(),
        ]);
    }

    public function setStatus(Request $request): JsonResponse
    {
        $d = $request->validate(['ids' => 'required|array|min:1|max:500', 'ids.*' => 'integer', 'status' => 'required|in:pending,solved']);
        $n = $this->scope()->whereIn('id', $d['ids'])->update([
            'status' => $d['status'],
            'solved_at' => $d['status'] === 'solved' ? now() : null,
            'solved_by' => $d['status'] === 'solved' ? auth()->id() : null,
        ]);

        return response()->json(['message' => "{$n} marked {$d['status']}.", 'updated' => $n]);
    }

    public function bulkDelete(Request $request): JsonResponse
    {
        $d = $request->validate(['ids' => 'nullable|array|max:1000', 'ids.*' => 'integer', 'all_solved' => 'nullable|boolean']);
        $q = $this->scope();
        if (! empty($d['all_solved'])) { $q->where('status', 'solved'); }
        elseif (! empty($d['ids'])) { $q->whereIn('id', $d['ids']); }
        else { abort(422, 'Pick at least one row.'); }
        $n = $q->delete();

        return response()->json(['message' => "{$n} deleted.", 'deleted' => $n]);
    }
}
