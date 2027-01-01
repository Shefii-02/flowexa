<?php

namespace App\Modules\SalesTracker\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Modules\SalesTracker\Support\SheetService;
use App\Modules\SalesTracker\Support\TrackerAccess;
use App\Modules\SalesTracker\Support\TrackerSheetSync;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class GoogleController extends Controller
{
    public function __construct(private readonly TrackerSheetSync $sync, private readonly SheetService $sheets) {}

    private function cid(): int { TrackerAccess::require(auth()->user(), TrackerAccess::MANAGE); return (int) auth()->user()->company_id; }

    public function show(): JsonResponse
    {
        $cid = $this->cid();
        return response()->json($this->sync->options(Company::find($cid)) + ['enabled' => $this->sync->enabled($cid)]);
    }

    public function update(Request $request): JsonResponse
    {
        $cid = $this->cid();
        $d = $request->validate(['enabled' => ['required', 'boolean']]);
        $this->sync->setEnabled($cid, (bool) $d['enabled']);
        return $this->show();
    }

    /** POST sales-tracker/months/{month}/resync */
    public function resync(string $month): JsonResponse
    {
        $cid = $this->cid();
        abort_unless(SheetService::validMonth($month), 422, 'Month must look like 2027-01.');
        $sheet = $this->sync->resync($this->sheets->forMonth($cid, $month));
        return response()->json(['google_url' => $sheet->google_url, 'sync_state' => $sheet->sync_state]);
    }
}
