<?php

namespace App\Http\Controllers\Admin;

use App\Models\User;
use App\Models\UserDevice;
use App\Support\AuditLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * POST /admin/users/{id}/transfer — hand a person's open work to someone else, and (optionally) disable them in the same step:
 * their leads, open tasks, WhatsApp conversations and open lead assignments move to the other person, then their sessions end.
 */
class UserLifecycleController extends AdminController
{
    public function preview(int $id): JsonResponse
    {
        $this->admin();
        return response()->json(['data' => $this->counts($id)]);
    }

    private function counts(int $id): array
    {
        $cid = $this->cid();
        $n = fn (string $table, string $col, ?callable $extra = null) => Schema::hasTable($table) ? (int) ($extra ? $extra(DB::table($table)->where('company_id', $cid)->where($col, $id)) : DB::table($table)->where('company_id', $cid)->where($col, $id))->count() : 0;
        return [
            'leads' => Schema::hasTable('leads') ? (int) DB::table('leads')->where('company_id', $cid)->whereNull('deleted_at')->where('assigned_to', $id)->count() : 0,
            'tasks' => $n('crm_tasks', 'assigned_to', fn ($q) => $q->where('status', 'open')),
            'conversations' => $n('wa_conversations', 'assigned_to', fn ($q) => $q->whereIn('status', ['open', 'pending'])),
            'assignments' => $n('lead_assignments', 'staff_id', fn ($q) => $q->whereIn('status', ['pending', 'assigned', 'accepted', 'ai_handling'])),
        ];
    }

    /** POST /admin/users/{id}/remove-section { section } — take an EXTRA access section away from a person (never their main one). */
    public function removeSection(Request $r, int $id): JsonResponse
    {
        $this->admin(); $cid = $this->cid();
        $d = $r->validate(['section' => 'required|string|in:' . implode(',', array_keys(config('access_sections')))]);
        $u = User::where('company_id', $cid)->findOrFail($id);
        $row = \App\Models\StaffAccessSection::where('user_id', $u->id)->where('section_key', $d['section'])->first();
        abort_unless($row, 404, 'They do not have that section.');
        abort_if($row->is_main, 422, 'That is their main section — change it under Staff access.');
        $row->delete();
        AuditLog::record('staff', 'access_changed', "Removed the " . config("access_sections.{$d['section']}.label", $d['section']) . " view from {$u->name}", ['user_id' => $u->id, 'section' => $d['section']]);
        return response()->json(['message' => "Removed the " . config("access_sections.{$d['section']}.label", $d['section']) . " view from {$u->name}."]);
    }

    public function transfer(Request $r, int $id): JsonResponse
    {
        $admin = $this->admin(); $cid = $this->cid();
        $d = $r->validate(['to_user_id' => 'required|integer', 'disable' => 'boolean']);
        $from = User::where('company_id', $cid)->findOrFail($id);
        $to = User::where('company_id', $cid)->where('is_active', true)->findOrFail($d['to_user_id']);
        abort_if($from->id === $to->id, 422, 'Pick someone else to hand the work to.');
        abort_if($from->isOwner() && !empty($d['disable']), 422, 'The owner cannot be disabled.');
        abort_if($from->id === $admin->id && !empty($d['disable']), 422, 'You cannot disable yourself.');

        $moved = DB::transaction(function () use ($cid, $from, $to) {
            $m = ['leads' => 0, 'tasks' => 0, 'conversations' => 0, 'assignments' => 0];
            if (Schema::hasTable('leads')) { $m['leads'] = DB::table('leads')->where('company_id', $cid)->whereNull('deleted_at')->where('assigned_to', $from->id)->update(['assigned_to' => $to->id, 'updated_at' => now()]); }
            if (Schema::hasTable('crm_tasks')) { $m['tasks'] = DB::table('crm_tasks')->where('company_id', $cid)->where('status', 'open')->where('assigned_to', $from->id)->update(['assigned_to' => $to->id]); }
            if (Schema::hasTable('wa_conversations')) { $m['conversations'] = DB::table('wa_conversations')->where('company_id', $cid)->whereIn('status', ['open', 'pending'])->where('assigned_to', $from->id)->update(['assigned_to' => $to->id]); }
            if (Schema::hasTable('lead_assignments')) { $m['assignments'] = DB::table('lead_assignments')->where('company_id', $cid)->whereIn('status', ['pending', 'assigned', 'accepted', 'ai_handling'])->where('staff_id', $from->id)->update(['staff_id' => $to->id]); }
            return $m;
        });

        AuditLog::record('staff', 'transferred', "Handed {$from->name}'s work to {$to->name}: {$moved['leads']} leads, {$moved['tasks']} tasks, {$moved['conversations']} chats", ['from' => $from->id, 'to' => $to->id] + $moved);
        if (!empty($d['disable'])) {
            $from->update(['is_active' => false]);   // the staff observer logs "disabled"
            $from->forceFill(['sessions_revoked_at' => now()])->save();
            UserDevice::where('user_id', $from->id)->whereNull('revoked_at')->update(['revoked_at' => now(), 'revoked_by' => $admin->id]);
        }
        return response()->json(['moved' => $moved, 'disabled' => !empty($d['disable']), 'message' => "Handed over to {$to->name}" . (!empty($d['disable']) ? " and {$from->name} was disabled." : '.')]);
    }
}
