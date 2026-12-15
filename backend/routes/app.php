<?php

use App\Http\Controllers\Mobile\LeadController;
use App\Http\Controllers\Mobile\SalesDashboardController;
use App\Http\Controllers\Mobile\SalesFeedController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Flutter app API
|--------------------------------------------------------------------------
| Loaded from routes/api.php inside the authenticated /api/v1 group, so every route here is /api/v1/app/* and already behind jwt.auth.
| Endpoints made for the Flutter app live here, apart from the web app's routes. Every OTHER api/v1 route is mirrored under /api/v1/app/* by routes/app_mirror.php,
| so the app can use one base URL (/api/v1/app) for everything.
*/
Route::prefix('app')->group(function () {
    // The Sales Home stat cards (My leads, New leads, Follow-ups, Missed, Called, Closed, Lost, Transferred) — own assigned leads only
    Route::get('sales/dashboard', [SalesDashboardController::class, 'show']);

    Route::get('sales/feed', [SalesFeedController::class, 'index']);   // Sales Home lists (hot leads / tasks / follow-ups / installments), a page at a time

    // Leads — reads (the writes still use the mirrored routes until they get their own controller)
    Route::prefix('leads')->middleware('permission:leads.view')->group(function () {
        Route::get('/', [LeadController::class, 'index']);
        Route::get('analytics', [LeadController::class, 'analytics']);
        Route::get('{lead}', [LeadController::class, 'show'])->whereNumber('lead');
    });
});

