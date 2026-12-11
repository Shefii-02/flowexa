<?php

namespace App\Http\Controllers\Admin;

use App\Support\AuditLog;
use App\Support\XlsxWriter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** POST /admin/export { datasets: [contacts, leads, staff, attendance] } → one Excel workbook, a sheet per dataset (up to 50,000 rows each). Admins only, and logged. */
class DataExportController extends AdminController
{
    private const CAP = 50000;

    public function __invoke(Request $r)
    {
        $this->admin(); $cid = $this->cid();
        $d = $r->validate(['datasets' => 'required|array|min:1', 'datasets.*' => 'in:contacts,leads,staff,attendance']);
        $book = XlsxWriter::make(); $counts = [];

        foreach (array_unique($d['datasets']) as $set) {
            [$head, $rows] = match ($set) {
                'contacts' => [['Name', 'Phone', 'Email', 'Created'], DB::table('contacts')->where('company_id', $cid)->whereNull('deleted_at')->orderBy('id')->limit(self::CAP)->get(['name', 'phone', 'email', 'created_at'])],
                'leads' => [['Name', 'Phone', 'Stage', 'Source', 'Assigned to', 'Sale value', 'Created'], DB::table('leads as l')->join('contacts as c', 'c.id', '=', 'l.contact_id')->leftJoin('users as u', 'u.id', '=', 'l.assigned_to')
                    ->where('l.company_id', $cid)->whereNull('l.deleted_at')->orderBy('l.id')->limit(self::CAP)->get(['c.name', 'c.phone', 'l.stage', 'l.source', 'u.name as owner', 'l.sale_value', 'l.created_at'])],
                'staff' => [['Name', 'Email', 'Phone', 'Role', 'Department', 'Active', 'Last login'], DB::table('users as u')->leftJoin('roles as r', 'r.id', '=', 'u.role_id')->where('u.company_id', $cid)->orderBy('u.name')->get(['u.name', 'u.email', 'u.phone', 'r.name as role', 'u.department', 'u.is_active', 'u.last_login_at'])],
                'attendance' => [['Date', 'Employee', 'Clock in', 'Clock out', 'Worked (min)', 'Late (min)', 'Overtime (min)', 'Status'], Schema::hasTable('hr_attendance') ? DB::table('hr_attendance as a')->join('users as u', 'u.id', '=', 'a.user_id')->where('a.company_id', $cid)
                    ->whereDate('a.work_date', '>=', now()->subDays(90))->orderByDesc('a.work_date')->limit(self::CAP)->get(['a.work_date', 'u.name', 'a.clock_in_at', 'a.clock_out_at', 'a.worked_minutes', 'a.late_minutes', 'a.overtime_minutes', 'a.status']) : collect()],
            };
            $sheet = [$head]; foreach ($rows as $x) { $sheet[] = array_map(fn ($v) => is_bool($v) ? ($v ? 'Yes' : 'No') : $v, array_values((array) $x)); }
            $book->sheet(ucfirst($set), $sheet, ['freeze' => [1, 0]]); $counts[$set] = count($sheet) - 1;
        }
        AuditLog::record('data', 'exported', 'Data exported: ' . implode(', ', array_map(fn ($k, $v) => "$k ($v)", array_keys($counts), $counts)), $counts);
        return $book->download('company-data-' . now()->format('Y-m-d') . '.xlsx');
    }
}
