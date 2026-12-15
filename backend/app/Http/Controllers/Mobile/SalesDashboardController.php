<?php

namespace App\Http\Controllers\Mobile;

use App\Http\Controllers\Controller;
use App\Http\Resources\Mobile\SalesDashboardResource;
use App\Services\Mobile\SalesDashboardService;
use Illuminate\Http\Request;

/** GET /api/v1/mobile/sales/dashboard — the signed-in salesperson's Home stat cards. Thin: the numbers come from SalesDashboardService. */
class SalesDashboardController extends Controller
{
    public function __construct(private readonly SalesDashboardService $dashboard) {}

    public function show(Request $request): SalesDashboardResource
    {
        return new SalesDashboardResource($this->dashboard->forUser($request->user()));
    }
}
