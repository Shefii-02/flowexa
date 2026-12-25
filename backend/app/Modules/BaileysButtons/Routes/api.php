<?php

use App\Modules\BaileysButtons\Http\Controllers\ActivityController;
use Illuminate\Support\Facades\Route;

// Flow Chat Button: Baileys-based flows, surveys and their activity log (the session routes stay in routes/api.php).
Route::prefix('v1/baileys')->middleware(['jwt.auth', 'company.active'])->group(function () {
    Route::get('activity', [ActivityController::class, 'index'])->middleware('permission:flow_builder.view');
});
