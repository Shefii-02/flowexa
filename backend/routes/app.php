<?php

use App\Http\Controllers\Mobile\SalesDashboardController;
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
});

