<?php

namespace App\Modules\Staff\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Staff\DTOs\CreateStaffDTO;
use App\Modules\Staff\DTOs\ResetPasswordDTO;
use App\Modules\Staff\DTOs\StaffFilterDTO;
use App\Modules\Staff\DTOs\UpdateStaffDTO;
use App\Modules\Staff\Http\Requests\CreateStaffRequest;
use App\Modules\Staff\Http\Requests\ResetPasswordRequest;
use App\Modules\Staff\Http\Requests\StaffFilterRequest;
use App\Modules\Staff\Http\Requests\UpdateStaffRequest;
use App\Modules\Staff\Http\Resources\RoleResource;
use App\Modules\Staff\Http\Resources\StaffCollection;
use App\Modules\Staff\Http\Resources\StaffPerformanceResource;
use App\Modules\Staff\Http\Resources\StaffResource;
use App\Modules\Staff\Services\StaffService;
use Illuminate\Http\JsonResponse;

class StaffController extends Controller
{
    public function __construct(
        private readonly StaffService $staffService,
    ) {}

    // ─── GET /staff ───────────────────────────────────────────────────────────
    public function index(StaffFilterRequest $request): JsonResponse
    {
        $paginator = $this->staffService->list(
            companyId: auth()->user()->company_id,
            filter:    StaffFilterDTO::fromRequest($request->validated()),
        );

        return (new StaffCollection($paginator))->response();
    }

    // ─── GET /staff/{id} ──────────────────────────────────────────────────────
    public function show(int $staff): JsonResponse
    {
        $user = $this->staffService->show(
            staffId:   $staff,
            companyId: auth()->user()->company_id,
        );

        return response()->json([
            'staff' => new StaffResource($user),
        ]);
    }

    // ─── POST /staff ──────────────────────────────────────────────────────────
    public function store(CreateStaffRequest $request): JsonResponse
    {
        $data = $request->validated();
        $invite = config('features.staff_invite') && $request->boolean('send_invite') && empty($data['password']);
        if ($invite) { $data['password'] = \Illuminate\Support\Str::random(32); }   // never known to anyone: the person sets their own
        $user = $this->staffService->create(
            companyId: auth()->user()->company_id,
            dto:       CreateStaffDTO::fromRequest($data),
        );
        $res = $invite ? \App\Modules\Staff\Support\StaffInvite::send($user, auth()->user()->name) : null;

        return response()->json([
            'message' => $invite ? ($res['sent'] ? "Invitation emailed to {$user->email}." : 'Staff member created — email is not set up, so copy the invitation link and send it yourself.') : 'Staff member created successfully.',
            'staff'   => new StaffResource($user),
            'invite_sent' => $res['sent'] ?? null, 'invite_link' => $invite && !$res['sent'] ? $res['link'] : null,
        ], 201);
    }

    // ─── POST /staff/{id}/invite — send (or resend) the set-your-password invitation ───
    public function invite(int $staff): JsonResponse
    {
        abort_unless(config('features.staff_invite'), 404);
        $user = User::where('company_id', auth()->user()->company_id)->findOrFail($staff);
        $res = \App\Modules\Staff\Support\StaffInvite::send($user, auth()->user()->name);
        return response()->json(['message' => $res['sent'] ? "Invitation emailed to {$user->email}." : 'Email is not set up — copy the link and send it yourself.', 'invite_sent' => $res['sent'], 'invite_link' => $res['sent'] ? null : $res['link']]);
    }

    // ─── PUT /staff/{id} ──────────────────────────────────────────────────────
    public function update(UpdateStaffRequest $request, int $staff): JsonResponse
    {
        $user = $this->staffService->update(
            staffId:   $staff,
            companyId: auth()->user()->company_id,
            dto:       UpdateStaffDTO::fromRequest($request->validated()),
        );

        return response()->json([
            'message' => 'Staff member updated.',
            'staff'   => new StaffResource($user),
        ]);
    }

    // ─── POST /staff/{id}/avatar ──────────────────────────────────────────────
    /** Optional profile photo for a staff member (Staff form). Stored like every profile photo — in the Media Library's "Profile Photos" folder. */
    public function avatar(\Illuminate\Http\Request $request, int $staff): JsonResponse
    {
        $request->validate(['avatar' => ['required', 'file', 'image', 'max:4096']]);
        $user = User::where('company_id', auth()->user()->company_id)->findOrFail($staff);
        $user->update(['avatar' => app(\App\Modules\Auth\Support\ProfilePhotoStorage::class)->store($user, $request->file('avatar'))]);

        return response()->json(['message' => 'Photo saved.', 'avatar' => $user->avatar]);
    }

    // ─── PATCH /staff/{id}/toggle-active ─────────────────────────────────────
    public function toggleActive(int $staff): JsonResponse
    {
        $user = $this->staffService->toggleActive(
            staffId:   $staff,
            companyId: auth()->user()->company_id,
        );

        $h = $user->is_active ? null : \App\Services\LeadAssignment\LeadHandoverService::lastResult((int) $user->id);
        $open = $user->is_active ? 0 : \App\Models\Lead::where('company_id', $user->company_id)->where('assigned_to', $user->id)->whereNotIn('stage', ['enrolled', 'lost'])->count();
        $note = $h && ($h['moved'] || $h['left'] || $open)
            ? " {$h['moved']} open lead(s)" . ($h['tasks'] ? " and {$h['tasks']} follow-up(s)" : '') . ' handed to colleagues.' . ($open ? " {$open} still with them — nobody could take them (everyone is at their lead limit or away); use Switch leads to move them." : '')
            : ($open ? " {$open} open lead(s) are still with them — use Switch leads to move them." : '');

        return response()->json([
            'message'   => ($user->is_active ? 'Staff activated.' : 'Staff deactivated.') . $note,
            'leads_handed_over' => $h['moved'] ?? 0, 'leads_left' => $open,
            'is_active' => $user->is_active,
            'staff'     => new StaffResource($user),
        ]);
    }

    // ─── PATCH /staff/{id}/reset-password ────────────────────────────────────
    public function resetPassword(ResetPasswordRequest $request, int $staff): JsonResponse
    {
        $this->staffService->resetPassword(
            staffId:   $staff,
            companyId: auth()->user()->company_id,
            dto:       ResetPasswordDTO::fromRequest($request->validated()),
        );

        return response()->json([
            'message' => 'Password reset successfully.',
        ]);
    }

    // ─── DELETE /staff/{id} ───────────────────────────────────────────────────
    public function destroy(int $staff): JsonResponse
    {
        $plan = request()->validate([
            'leads'                 => ['nullable', 'array'], 'leads.action' => ['nullable', 'in:transfer,unassign'], 'leads.to_user_id' => ['nullable', 'integer'],
            'installments'          => ['nullable', 'array'], 'installments.action' => ['nullable', 'in:transfer,unassign,none'], 'installments.to_user_id' => ['nullable', 'integer'],
            'incentives'            => ['nullable', 'array'], 'incentives.action' => ['nullable', 'in:transfer,cancel,keep'], 'incentives.to_user_id' => ['nullable', 'integer'],
        ]);
        $this->staffService->delete(
            staffId:   $staff,
            companyId: auth()->user()->company_id,
            plan:      $plan,
        );

        return response()->json([
            'message' => 'Staff member removed.',
        ]);
    }

    // ─── GET /staff/performance ───────────────────────────────────────────────
    public function performance(): JsonResponse
    {
        $data = $this->staffService->performance(auth()->user()->company_id);

        return response()->json([
            'performance' => StaffPerformanceResource::collection($data),
        ]);
    }

    // ─── GET /staff/departments ───────────────────────────────────────────────
    public function departments(): JsonResponse
    {
        $departments = $this->staffService->departments(auth()->user()->company_id);

        return response()->json([
            'departments' => $departments->values(),
        ]);
    }
}

