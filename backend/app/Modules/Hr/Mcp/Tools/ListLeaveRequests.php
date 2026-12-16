<?php

namespace App\Modules\Hr\Mcp\Tools;

use App\Mcp\TeamzoTool;
use App\Models\User;
use App\Modules\Hr\Models\HrLeaveRequest;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

/**
 * Portal: GET hr/leave?scope=mine|team (self service, module hr). scope=team needs hr.leave.approve or hr.manage; without it the portal
 * quietly falls back to the caller's own requests, and so does this tool. A team view is narrowed by User::hrScopeIds() like the other
 * HR screens (the portal's leave list does not narrow it yet; the tool is the stricter of the two).
 */
#[IsReadOnly]
#[IsDestructive(false)]
class ListLeaveRequests extends TeamzoTool
{
    protected string $name = 'list_leave_requests';

    protected string $description = 'List leave requests: your own by default, or the team\'s with scope "team" if you can approve leave. Filter by status or by a date the leave covers.';

    protected ?string $module = 'hr';

    public function schema(JsonSchema $schema): array
    {
        return [
            'scope'   => $schema->string()->description('mine (default) or team (needs leave-approval access).'),
            'status'  => $schema->string()->description('pending, approved, rejected or cancelled.'),
            'user_id' => $schema->integer()->description('Team scope only: one staff member.'),
            'date'    => $schema->string()->description('YYYY-MM-DD: requests that cover this day.'),
            ...$this->pageSchema($schema),
        ];
    }

    protected function run(Request $request, User $user): array
    {
        $data = $request->validate([
            'scope'   => ['nullable', Rule::in(['mine', 'team'])],
            'status'  => ['nullable', Rule::in(['pending', 'approved', 'rejected', 'cancelled'])],
            'user_id' => ['nullable', 'integer'],
            'date'    => ['nullable', 'date'],
        ]);
        ['page' => $page, 'per_page' => $per] = $this->page($request);

        $q = HrLeaveRequest::where('company_id', $user->company_id)
            ->with('leaveType:id,name', 'user:id,name', 'reviewer:id,name')
            ->when(!empty($data['status']), fn ($x) => $x->where('status', $data['status']))
            ->when(!empty($data['date']), fn ($x) => $x->whereDate('start_date', '<=', $data['date'])->whereDate('end_date', '>=', $data['date']))
            ->orderByDesc('start_date')->orderByDesc('id');

        $canApprove = $user->isOwner() || $user->isSuperAdmin() || $user->hasAnyPermission(['hr.leave.approve', 'hr.manage']);
        if (($data['scope'] ?? 'mine') === 'team' && $canApprove) {
            $scope = $user->hrScopeIds();
            $q->when($scope !== null, fn ($x) => $x->whereIn('user_id', $scope))
              ->when(!empty($data['user_id']), fn ($x) => $x->where('user_id', (int) $data['user_id']));
        } else {
            $q->where('user_id', $user->id);
        }

        return $this->paginated($q->paginate($per, ['*'], 'page', $page), fn (HrLeaveRequest $l) => [
            'id'          => $l->id,
            'user'        => $l->user ? ['id' => $l->user->id, 'name' => $l->user->name] : null,
            'leave_type'  => $l->leaveType?->name,
            'start_date'  => $l->start_date?->toDateString(),
            'end_date'    => $l->end_date?->toDateString(),
            'days'        => (float) $l->days,
            'half_day'    => (bool) $l->half_day,
            'reason'      => $l->reason,
            'status'      => $l->status,
            'reviewed_by' => $l->reviewer?->name,
            'reviewed_at' => $l->reviewed_at?->toIso8601String(),
            'review_note' => $l->review_note,
        ]);
    }
}
