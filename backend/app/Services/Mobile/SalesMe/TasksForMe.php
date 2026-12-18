<?php

namespace App\Services\Mobile\SalesMe;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * GET /app/sales/me/tasks?scope=overdue|today|upcoming|done — my calls, meetings and to-dos (not follow-ups).
 * No scope = open and due by end of today (overdue + today); an unknown scope is ignored. `counts` {overdue, today, upcoming, done} always rides along. upcoming = still open and scheduled after today.
 */
class TasksForMe extends MyTaskList
{
    public function tab(): string
    {
        return 'tasks';
    }

    protected function followups(): bool
    {
        return false;
    }

    protected function scope(Request $r): ?string
    {
        return in_array($r->query('scope'), ['overdue', 'today', 'upcoming', 'done'], true) ? (string) $r->query('scope') : null;
    }

    protected function counts(User $u, Request $r): ?array
    {
        $startOfToday = now()->startOfDay()->toDateTimeString();
        $endOfToday = now()->endOfDay()->toDateTimeString();
        $base = fn () => DB::table('crm_tasks as t')->where('t.company_id', (int) $u->company_id)->where('t.assigned_to', $u->id)->where('t.type', '!=', 'followup');

        return $this->safe(fn () => [
            'overdue' => $base()->where('t.status', 'open')->where('t.due_at', '<', $startOfToday)->count(),
            'today'   => $base()->where('t.status', 'open')->whereBetween('t.due_at', [$startOfToday, $endOfToday])->count(),
            'upcoming' => $base()->where('t.status', 'open')->where('t.due_at', '>', $endOfToday)->count(),
            'done'    => $base()->where('t.status', 'done')->where('t.completed_at', '>=', $startOfToday)->count(),
        ], ['overdue' => 0, 'today' => 0, 'upcoming' => 0, 'done' => 0]);
    }
}
