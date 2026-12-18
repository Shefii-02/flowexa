<?php

use App\Http\Controllers\Mobile\SalesHomeController;
use App\Services\Mobile\SalesTeam\SalesTeamLists;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Flutter app · Sales Home
|--------------------------------------------------------------------------
| Required from routes/app.php inside Route::prefix('app'), so every path here is /api/v1/app/sales/* behind jwt.auth. All of them go to SalesHomeController.
*/
Route::prefix('sales')->controller(SalesHomeController::class)->group(function () {
    Route::get('dashboard', 'dashboard');   // stat cards (own assigned leads only)
    Route::get('feed', 'feed');             // ORIGINAL combined lists route (?tab=hot|tasks|followups|installments), kept for apps already installed

    // the My leads page: ?filter=all|new|contacted|follow_ups|missed|called|won|lost|transferred|installments_missed|installments_upcoming|tasks_missed|tasks_pending|tasks_upcoming
    Route::get('my_leads', 'myLeads');

    // for me — the signed-in person's own items, one endpoint per list (offset + limit ≤ 30)
    Route::prefix('me')->group(function () {
        Route::get('hot-leads', 'hotLeads');
        Route::get('tasks', 'tasks');               // ?scope=overdue|today|done
        Route::get('follow-ups', 'followUps');
        Route::get('installments', 'installments');
    });

    // for team — team heads only: the control panel, and one drill-down per kind (offset + limit ≤ 50)
    Route::get('team', 'team');
    Route::get('team/{kind}', 'teamList')->whereIn('kind', array_keys(SalesTeamLists::LISTS));
});
