<?php

namespace App\Modules\Lead\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Quick WhatsApp messages (price list, brochure link, payment link …): everyone with leads can send them; managers keep the list. {name} {staff} {company} are filled in. */
class QuickMessageController extends Controller
{
    private function cid(): int { return (int) auth()->user()->company_id; }
    private function manager(): bool { $u = auth()->user(); return $u->isOwner() || $u->hasPermission('leads.manage'); }

    public function index(): JsonResponse
    {
        return response()->json(['can_manage' => $this->manager(), 'data' => DB::table('quick_messages')->where('company_id', $this->cid())->orderBy('sort')->orderBy('id')->get(['id', 'title', 'body'])]);
    }

    public function store(Request $r): JsonResponse
    {
        abort_unless($this->manager(), 403, 'Only a lead manager can change the quick messages.');
        $d = $r->validate(['title' => 'required|string|max:80', 'body' => 'required|string|max:2000']);
        $id = DB::table('quick_messages')->insertGetId($d + ['company_id' => $this->cid(), 'created_by' => auth()->id(), 'sort' => (int) DB::table('quick_messages')->where('company_id', $this->cid())->max('sort') + 1, 'created_at' => now(), 'updated_at' => now()]);
        return response()->json(['id' => $id], 201);
    }

    public function update(Request $r, int $id): JsonResponse
    {
        abort_unless($this->manager(), 403, 'Only a lead manager can change the quick messages.');
        $d = $r->validate(['title' => 'required|string|max:80', 'body' => 'required|string|max:2000']);
        DB::table('quick_messages')->where('company_id', $this->cid())->where('id', $id)->update($d + ['updated_at' => now()]);
        return response()->json(['message' => 'Saved.']);
    }

    public function destroy(int $id): JsonResponse
    {
        abort_unless($this->manager(), 403, 'Only a lead manager can change the quick messages.');
        DB::table('quick_messages')->where('company_id', $this->cid())->where('id', $id)->delete();
        return response()->json(['message' => 'Deleted.']);
    }
}
