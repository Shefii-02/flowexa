<?php

namespace App\Modules\Staff\Repositories;

use App\Models\Lead;
use App\Models\Role;
use App\Models\User;
use App\Modules\Staff\DTOs\CreateStaffDTO;
use App\Modules\Staff\DTOs\ResetPasswordDTO;
use App\Modules\Staff\DTOs\StaffFilterDTO;
use App\Modules\Staff\DTOs\StaffPerformanceDTO;
use App\Modules\Staff\DTOs\UpdateStaffDTO;
use App\Modules\Staff\Repositories\Interfaces\StaffRepositoryInterface;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Hash;

class StaffRepository implements StaffRepositoryInterface
{
    // ─── Paginate staff list ──────────────────────────────────────────────────
    public function paginate(int $companyId, StaffFilterDTO $filter): LengthAwarePaginator
    {
        return User::with('role')
            ->where('company_id', $companyId)
            ->withCount([
                'leads as total_leads',
                'leads as active_leads' => fn($q) => $q->whereNotIn('stage', ['enrolled', 'lost']),
            ])
            ->when($filter->search, fn($q) =>
                $q->where(fn($inner) =>
                    $inner->where('name',  'like', "%{$filter->search}%")
                          ->orWhere('email','like', "%{$filter->search}%")
                          ->orWhere('phone','like', "%{$filter->search}%")
                )
            )
            ->when($filter->role, fn($q) =>
                $q->whereHas('role', fn($r) => $r->where('name', $filter->role))
            )
            ->when($filter->department, fn($q) =>
                $q->where('department', $filter->department)
            )
            ->when(!is_null($filter->isActive), fn($q) =>
                $q->where('is_active', $filter->isActive)
            )
            ->latest()
            ->paginate($filter->perPage, ['*'], 'page', $filter->page);
    }

    // ─── Find by ID scoped to company ────────────────────────────────────────
    public function findById(int $id, int $companyId): ?User
    {
        return User::with(['role'])
            ->withCount([
                'leads as total_leads',
                'leads as active_leads'    => fn($q) => $q->whereNotIn('stage', ['enrolled','lost']),
                'leads as enrolled_leads'  => fn($q) => $q->where('stage','enrolled'),
            ])
            ->where('id', $id)
            ->where('company_id', $companyId)
            ->first();
    }

    // ─── Create staff member ──────────────────────────────────────────────────
    public function create(int $companyId, CreateStaffDTO $dto): User
    {
        $user = User::create([
            'company_id' => $companyId,
            'role_id'    => $dto->roleId,
            'name'       => $dto->name,
            'email'      => $dto->email,
            'password'   => Hash::make($dto->password),
            'phone'      => $dto->phone,
            'department' => $dto->department,
            'max_leads'  => $dto->maxLeads,
            'lead_weight' => max(1, min(10, $dto->leadWeight)),
            'is_active'  => true,
        ]);

        return $user->load('role');
    }

    // ─── Update staff member ──────────────────────────────────────────────────
    public function update(User $user, UpdateStaffDTO $dto): User
    {
        $data = array_filter([
            'name'       => $dto->name,
            'role_id'    => $dto->roleId,
            'phone'      => $dto->phone,
            'email'      => $dto->email,
            'department' => $dto->department,
            'max_leads'  => $dto->maxLeads,
            'lead_weight' => $dto->leadWeight !== null ? max(1, min(10, $dto->leadWeight)) : null,
            'is_active'  => $dto->isActive,
        ], fn($v) => !is_null($v));

        $user->update($data);
        return $user->fresh('role');
    }

    // ─── Toggle active status ─────────────────────────────────────────────────
    public function toggleActive(User $user): User
    {
        $user->update(['is_active' => !$user->is_active]);
        return $user->fresh('role');
    }

    // ─── Reset password ───────────────────────────────────────────────────────
    public function resetPassword(User $user, ResetPasswordDTO $dto): void
    {
        $user->update(['password' => Hash::make($dto->password)]);
    }

    // ─── Soft delete staff ────────────────────────────────────────────────────
    public function delete(User $user): void
    {
        $user->delete();
    }

    // ─── Performance data for all counsellors/team leads ─────────────────────
    public function getPerformance(int $companyId): Collection
    {
        // Everyone who can hold leads: active staff of the company except viewers / platform accounts. Role names come in two
        // spellings (system roles lowercase, a company's own roles Title Case — "Admin", "Sales Agent"), so match case-insensitively
        // and by exclusion, not by a fixed lowercase list that hides every company-defined role.
        return User::with('role')
            ->where('company_id', $companyId)
            ->where('is_active', true)
            ->whereHas('role', fn($q) =>
                $q->whereNotIn(\Illuminate\Support\Facades\DB::raw('LOWER(name)'), ['viewer', 'superadmin', 'superadmin_staff'])
            )
            ->withCount([
                'leads as total_leads',
                'leads as new_leads'        => fn($q) => $q->where('stage', 'new'),
                'leads as contacted_leads'  => fn($q) => $q->where('stage', 'contacted'),
                'leads as follow_up_leads'  => fn($q) => $q->where('stage', 'follow_up'),
                'leads as enrolled_leads'   => fn($q) => $q->where('stage', 'enrolled'),
                'leads as lost_leads'       => fn($q) => $q->where('stage', 'lost'),
                'leads as active_leads'     => fn($q) => $q->whereNotIn('stage', ['enrolled','lost']),
            ])
            ->get()
            ->map(fn(User $u) => new StaffPerformanceDTO(
                userId:          $u->id,
                name:            $u->name,
                email:           $u->email,
                department:      $u->department,
                role:            $u->role?->label,
                totalLeads:      $u->total_leads,
                newLeads:        $u->new_leads,
                contactedLeads:  $u->contacted_leads,
                followUpLeads:   $u->follow_up_leads,
                enrolledLeads:   $u->enrolled_leads,
                lostLeads:       $u->lost_leads,
                conversionRate:  $u->total_leads
                    ? round(($u->enrolled_leads / $u->total_leads) * 100, 1)
                    : 0.0,
                activeLeads:     $u->active_leads,
                maxLeads:        $u->max_leads,
                capacityPercent: $u->max_leads
                    ? round(($u->active_leads / $u->max_leads) * 100, 1)
                    : 0.0,
            ));
    }

    // ─── Distinct departments in this company ─────────────────────────────────
    public function getDepartments(int $companyId): Collection
    {
        return User::where('company_id', $companyId)
            ->whereNotNull('department')
            ->distinct()
            ->orderBy('department')
            ->pluck('department');
    }

    // ─── All assignable roles (system roles excl. superadmin/owner + company-specific) ──
    public function getRoles(?int $companyId = null): Collection
    {
        return Role::withCount('users')
            ->where(function ($q) use ($companyId) {
                // System roles visible to everyone (except superadmin / owner)
                $q->where(function ($inner) {
                    $inner->whereNull('company_id')
                          ->whereNotIn('name', ['superadmin', 'owner']);
                });
                // Company-specific roles for this company
                if ($companyId) {
                    $q->orWhere('company_id', $companyId);
                }
            })
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();
    }

    // ─── Find a role by ID ────────────────────────────────────────────────────
    // Scoped to the given company (or a global system role, company_id null) — a bare
    // Role::find() would let a company assign another tenant's custom role by id, handing
    // the assigned staff member whatever permission set that other company configured.
    public function findRole(int $roleId, ?int $companyId = null): ?Role
    {
        return Role::where('id', $roleId)
            ->when($companyId, fn ($q) => $q->where(fn ($q2) => $q2->where('company_id', $companyId)->orWhereNull('company_id')))
            ->first();
    }

    // ─── Count active leads for a user ────────────────────────────────────────
    public function countActiveLeads(int $userId): int
    {
        return Lead::where('assigned_to', $userId)
            ->whereNotIn('stage', ['enrolled', 'lost'])
            ->count();
    }

    // ─── Unassign all leads from a user ──────────────────────────────────────
    public function unassignLeads(int $userId): void
    {
        Lead::where('assigned_to', $userId)
            ->update([
                'assigned_to' => null,
                'assigned_by' => null,
            ]);
    }
}
