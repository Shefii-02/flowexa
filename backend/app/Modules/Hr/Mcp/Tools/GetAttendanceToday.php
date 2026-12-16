<?php

namespace App\Modules\Hr\Mcp\Tools;

use App\Mcp\TeamzoTool;
use App\Models\User;
use App\Modules\Hr\Models\HrAttendance;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

/**
 * Portal: GET hr/attendance with no date (today), permission hr.manage / hr.attendance.view_all / staff.view, module hr.
 * Managers set to "my team only" (User::hrScopeIds) see just themselves and their team. Photos and GPS are left out.
 */
#[IsReadOnly]
#[IsDestructive(false)]
class GetAttendanceToday extends TeamzoTool
{
    protected string $name = 'get_attendance_today';

    protected string $description = 'Who is in today: each staff member\'s clock-in and clock-out, status (present, absent, on leave, half day), late minutes and worked minutes. Managers only; team leads see their team.';

    protected ?string $module = 'hr';

    protected array $permissions = ['hr.manage', 'hr.attendance.view_all', 'staff.view'];

    public function schema(JsonSchema $schema): array
    {
        return [
            'status'  => $schema->string()->description('present, absent, on_leave, half_day or weekly_off.'),
            'user_id' => $schema->integer()->description('Only this staff member.'),
            ...$this->pageSchema($schema),
        ];
    }

    protected function run(Request $request, User $user): array
    {
        $data = $request->validate(['status' => ['nullable', 'string', 'max:20'], 'user_id' => ['nullable', 'integer']]);
        ['page' => $page, 'per_page' => $per] = $this->page($request);
        $scope = $user->hrScopeIds();   // null = the whole company

        $p = HrAttendance::where('company_id', $user->company_id)
            ->when($scope !== null, fn ($q) => $q->whereIn('user_id', $scope))
            ->with('user:id,name')
            ->when(!empty($data['user_id']), fn ($q) => $q->where('user_id', (int) $data['user_id']))
            ->when(!empty($data['status']), fn ($q) => $q->where('status', $data['status']))
            ->whereDate('work_date', today())
            ->orderBy('clock_in_at')->orderBy('id')
            ->paginate($per, ['*'], 'page', $page);

        return $this->paginated($p, fn (HrAttendance $a) => [
            'id'                 => $a->id,
            'user_id'            => (int) $a->user_id,
            'name'               => $a->user?->name,
            'work_date'          => $a->work_date?->toDateString(),
            'status'             => $a->status,
            'clock_in_at'        => $a->clock_in_at?->toIso8601String(),
            'clock_out_at'       => $a->clock_out_at?->toIso8601String(),
            'work_mode'          => $a->work_mode,
            'late_minutes'       => (int) $a->late_minutes,
            'early_leave_minutes' => (int) $a->early_leave_minutes,
            'overtime_minutes'   => (int) $a->overtime_minutes,
            'break_minutes'      => (int) $a->break_minutes,
            'worked_minutes'     => (int) $a->worked_minutes,
            'missing_punch'      => (bool) $a->missing_punch,
        ]);
    }
}
