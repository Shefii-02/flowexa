<?php

namespace App\Modules\SalesTracker\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\SalesTracker\Support\SheetService;
use App\Modules\SalesTracker\Support\TrackerAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SheetController extends Controller
{
    public function __construct(private readonly SheetService $sheets) {}

    private function month(string $month): string
    {
        abort_unless(SheetService::validMonth($month), 422, 'Month must look like 2027-01.');
        return $month;
    }

    /** Anyone with any Sales Tracker permission may open the tracker; what they then see is decided by view_all. */
    private function viewer(): \App\Models\User
    {
        $u = auth()->user();
        abort_unless(collect([TrackerAccess::VIEW, TrackerAccess::VIEW_ALL, TrackerAccess::MANAGE, TrackerAccess::TEMPLATES, TrackerAccess::VERIFY])->contains(fn ($p) => TrackerAccess::can($u, $p)), 403, 'You do not have permission for this.');
        return $u;
    }

    /** GET sales-tracker/months/{month} — the sheet (columns), the targets this person may see, and the staff list for people who manage them. */
    public function show(string $month): JsonResponse
    {
        $u = $this->viewer(); $cid = (int) $u->company_id;
        $sheet = $this->sheets->forMonth($cid, $this->month($month));
        $targets = $this->sheets->targets($cid, $month);
        $all = TrackerAccess::can($u, TrackerAccess::VIEW_ALL) || TrackerAccess::can($u, TrackerAccess::TEMPLATES);
        if (!$all) { $targets = array_intersect_key($targets, [(int) $u->id => true]); }
        $staff = $all ? DB::table('users')->where('company_id', $cid)->whereNull('deleted_at')->orderBy('name')->get(['id', 'name']) : [];
        return response()->json(['sheet' => $sheet, 'targets' => (object) $targets, 'staff' => $staff]);
    }

    public function chooseTemplate(Request $request, string $month): JsonResponse
    {
        $u = auth()->user(); TrackerAccess::require($u, TrackerAccess::TEMPLATES);
        $d = $request->validate(['template_id' => ['required', 'integer']]);
        return response()->json(['sheet' => $this->sheets->chooseTemplate((int) $u->company_id, $this->month($month), (int) $d['template_id'])]);
    }

    public function updateTemplate(string $month): JsonResponse
    {
        $u = auth()->user(); TrackerAccess::require($u, TrackerAccess::TEMPLATES);
        $sheet = $this->sheets->forMonth((int) $u->company_id, $this->month($month));
        return response()->json(['sheet' => $this->sheets->updateToLatest($sheet)]);
    }

    /** PUT sales-tracker/months/{month}/targets/{userId} — {month} may be `common` for the target every month without its own uses. */
    public function setTarget(Request $request, string $month, int $userId): JsonResponse
    {
        $u = auth()->user(); TrackerAccess::require($u, TrackerAccess::TEMPLATES);
        $d = $request->validate(['amount' => ['required', 'numeric', 'min:0']]);
        $m = $month === 'common' ? null : $this->month($month);
        abort_unless(DB::table('users')->where('id', $userId)->where('company_id', $u->company_id)->exists(), 404);
        $this->sheets->setTarget((int) $u->company_id, $userId, $m, (float) $d['amount']);
        return response()->json(['saved' => true]);
    }
}
