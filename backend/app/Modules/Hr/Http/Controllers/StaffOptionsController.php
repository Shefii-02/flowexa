<?php

namespace App\Modules\Hr\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;

/** Just the names HR pickers need (leave for, sale by, payroll row): id and name of the company's active people. Opens to HR roles without the full staff list (staff.view). */
class StaffOptionsController extends Controller
{
    public function __invoke(): JsonResponse
    {
        $rows = User::where('company_id', auth()->user()->company_id)->where('is_active', true)->orderBy('name')->get(['id', 'name'])
            ->map(fn ($u) => ['id' => (int) $u->id, 'name' => $u->name])->values();
        return response()->json(['data' => $rows]);
    }
}
