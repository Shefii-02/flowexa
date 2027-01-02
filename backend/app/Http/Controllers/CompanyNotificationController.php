<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Company admin: which staff receive each company-wide notification (push + bell), and a Test button that reaches only them. */
class CompanyNotificationController extends Controller
{
    private function types(): array { return (array) config('company_notifications.types'); }

    /** GET /company-notifications — every type with its service, and the staff ticked for it; plus the staff list. */
    public function index(): JsonResponse
    {
        $cid = (int) auth()->user()->company_id;
        $picked = DB::table('company_notification_recipients')->where('company_id', $cid)->get()->groupBy('type');
        $types = [];
        foreach ($this->types() as $key => [$service, $label, $desc]) {
            $types[] = ['type' => $key, 'service' => $service, 'label' => $label, 'description' => $desc,
                'user_ids' => ($picked[$key] ?? collect())->pluck('user_id')->map(fn ($v) => (int) $v)->values()->all(),
                'default' => !isset($picked[$key])];   // nobody ticked yet → goes to the people who manage settings
        }
        $staff = User::with('role:id,name')->where('company_id', $cid)->where('is_active', true)->orderBy('name')->get(['id', 'name', 'role_id'])
            ->map(fn ($u) => ['id' => $u->id, 'name' => $u->name, 'role' => $u->role?->name])->values();
        return response()->json(['data' => ['types' => $types, 'staff' => $staff]]);
    }

    /** PUT /company-notifications/{type} { user_ids: [] } */
    public function update(Request $request, string $type): JsonResponse
    {
        abort_unless(isset($this->types()[$type]), 404);
        $cid = (int) auth()->user()->company_id;
        $d = $request->validate(['user_ids' => ['present', 'array'], 'user_ids.*' => ['integer']]);
        $ids = User::where('company_id', $cid)->where('is_active', true)->whereIn('id', $d['user_ids'])->pluck('id')->all();
        DB::transaction(function () use ($cid, $type, $ids) {
            DB::table('company_notification_recipients')->where('company_id', $cid)->where('type', $type)->delete();
            $now = now();
            if ($ids) {
                DB::table('company_notification_recipients')->insert(array_map(fn ($id) => ['company_id' => $cid, 'type' => $type, 'user_id' => $id, 'created_at' => $now, 'updated_at' => $now], $ids));
            }
        });
        return response()->json(['data' => ['type' => $type, 'user_ids' => array_map('intval', $ids)]]);
    }

    /** POST /company-notifications/{type}/test — a test of this type, sent ONLY to the staff who receive it. */
    public function test(string $type): JsonResponse
    {
        abort_unless(isset($this->types()[$type]), 404);
        $cid = (int) auth()->user()->company_id;
        $label = $this->types()[$type][1];
        $ids = \App\Services\NotificationRouting::recipients($cid, $type);
        $push = app(\App\Services\FirebasePushService::class);
        foreach ($ids as $id) {
            $push->sendToUser((int) $id, $type, "🧪 Test — {$label}", "This is a test of the “{$label}” notification. You receive it because the admin chose you for it.", ['action' => 'open_notifications', 'is_test' => '1']);
        }
        $names = User::whereIn('id', $ids)->orderBy('name')->pluck('name')->all();
        return response()->json(['data' => ['sent_to' => $names, 'count' => count($names)]]);
    }
}
