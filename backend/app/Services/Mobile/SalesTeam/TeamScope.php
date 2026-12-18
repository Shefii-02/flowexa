<?php

namespace App\Services\Mobile\SalesTeam;

use App\Models\User;
use App\Modules\Analytics\Http\Controllers\TeamMembersController;
use App\Modules\Hr\Models\HrAttendance;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Who a team head sees: everyone for the owner / admin, otherwise only the people they lead (plus leads nobody owns). One place for the rule, shared by every Team list and the panel. */
class TeamScope
{
    private function __construct(public readonly User $user) {}

    /** 403 unless the person leads a team. */
    public static function for(User $u): self
    {
        $u->loadMissing('role');
        abort_unless(TeamMembersController::canSeeTeam($u) || count((array) $u->accessible_user_ids) > 0, 403, 'Team view is only for people who lead a team.');

        return new self($u);
    }

    public function companyId(): int
    {
        return (int) $this->user->company_id;
    }

    /** Staff ids this person leads; null = the whole company (owner / admin). */
    public function ids(): ?array
    {
        $u = $this->user;
        if ($u->isSuperAdmin() || $u->isOwner() || $u->role?->name === 'admin') return null;

        return $u->leadOwnerIds();
    }

    public function staff(): Collection
    {
        $ids = $this->ids();

        return User::where('company_id', $this->companyId())->where('is_active', true)
            ->when($ids !== null, fn ($q) => $q->whereIn('id', $ids))
            ->get(['id', 'name', 'avatar']);
    }

    public function staffIds(): array
    {
        return $this->staff()->pluck('id')->all();
    }

    /** The people I lead who have not clocked in today (a person with no attendance row at all is absent too). */
    public function absentIds(): array
    {
        $ids = $this->staffIds();
        try {
            $in = HrAttendance::where('company_id', $this->companyId())->whereDate('work_date', today())->whereIn('user_id', $ids)->whereNotNull('clock_in_at')->pluck('user_id')->all();
        } catch (\Throwable $e) {
            report($e);
            $in = [];
        }

        return array_values(array_diff($ids, $in));
    }

    /** The company's live leads; with $ids, only those owned by them or by nobody. */
    public function leads(?array $ids)
    {
        return DB::table('leads')->where('leads.company_id', $this->companyId())->whereNull('leads.deleted_at')
            ->when($ids !== null, fn ($q) => $q->where(fn ($w) => $w->whereIn('leads.assigned_to', $ids)->orWhereNull('leads.assigned_to')));
    }
}
