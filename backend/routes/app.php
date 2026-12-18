<?php

use App\Http\Controllers\Mobile\LeadController;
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
    require __DIR__ . '/sales_home.php';   // the Sales Home: stat cards, "for me" lists, "for team" lists

    // Leads — reads (the writes still use the mirrored routes until they get their own controller)
    Route::prefix('leads')->middleware('permission:leads.view')->group(function () {
        Route::get('/', [LeadController::class, 'index']);
        Route::get('analytics', [LeadController::class, 'analytics']);
        Route::get('{lead}', [LeadController::class, 'show'])->whereNumber('lead');
    });
});

