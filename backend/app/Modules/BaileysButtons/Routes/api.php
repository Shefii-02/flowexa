<?php

use App\Modules\BaileysButtons\Http\Controllers\ActivityController;
use App\Modules\BaileysButtons\Http\Controllers\ChatsController;
use App\Modules\BaileysButtons\Http\Controllers\FlowController;
use App\Modules\BaileysButtons\Http\Controllers\NodeController;
use App\Modules\BaileysButtons\Http\Controllers\NumberController;
use App\Modules\BaileysButtons\Http\Controllers\SurveyController;
use App\Modules\BaileysButtons\Http\Controllers\WebhookLogController;
use Illuminate\Support\Facades\Route;

// Flow Chat Button: Baileys-based flows, surveys and their activity log (the session routes stay in routes/api.php).
Route::prefix('v1/baileys')->middleware(['jwt.auth', 'company.active'])->group(function () {
    Route::get('activity', [ActivityController::class, 'index'])->middleware('permission:flow_builder.view');
    Route::get('webhook-log', [WebhookLogController::class, 'index'])->middleware('permission:flow_builder.view');
    Route::middleware('permission:flow_builder.view')->group(function () {
        Route::get('chats', [ChatsController::class, 'index']);
        Route::get('chats/{id}/messages', [ChatsController::class, 'messages'])->whereNumber('id');
        Route::post('chats/{id}/read', [ChatsController::class, 'read'])->whereNumber('id');
    });

    Route::middleware('permission:flow_builder.view')->group(function () {
        Route::get('numbers', [NumberController::class, 'index']);
        Route::get('numbers/{id}', [NumberController::class, 'show'])->whereNumber('id');
        Route::get('flows', [FlowController::class, 'index']);
        Route::get('flows/{id}', [FlowController::class, 'show'])->whereNumber('id');
        Route::get('flows/{flowId}/nodes', [NodeController::class, 'index'])->whereNumber('flowId');
        Route::get('surveys', [SurveyController::class, 'index']);
        Route::get('surveys/{id}', [SurveyController::class, 'show'])->whereNumber('id');
        Route::get('surveys/{id}/responses', [SurveyController::class, 'responses'])->whereNumber('id');
    });
    Route::middleware('permission:flow_builder.manage')->group(function () {
        Route::post('numbers', [NumberController::class, 'store']);
        Route::put('numbers/{id}', [NumberController::class, 'update'])->whereNumber('id');
        Route::post('numbers/{id}/reconnect', [NumberController::class, 'reconnect'])->whereNumber('id');
        Route::delete('numbers/{id}', [NumberController::class, 'destroy'])->whereNumber('id');
        Route::post('flows/seed-samples', [FlowController::class, 'seedSamples']);
        Route::post('flows', [FlowController::class, 'store']);
        Route::put('flows/{id}', [FlowController::class, 'update'])->whereNumber('id');
        Route::delete('flows/{id}', [FlowController::class, 'destroy'])->whereNumber('id');
        Route::post('flows/{id}/activate', [FlowController::class, 'activate'])->whereNumber('id');
        Route::post('flows/{id}/deactivate', [FlowController::class, 'deactivate'])->whereNumber('id');
        Route::post('flows/{flowId}/nodes', [NodeController::class, 'store'])->whereNumber('flowId');
        Route::put('flows/{flowId}/nodes/{id}', [NodeController::class, 'update'])->whereNumber(['flowId', 'id']);
        Route::delete('flows/{flowId}/nodes/{id}', [NodeController::class, 'destroy'])->whereNumber(['flowId', 'id']);
        Route::post('surveys', [SurveyController::class, 'store']);
        Route::put('surveys/{id}', [SurveyController::class, 'update'])->whereNumber('id');
        Route::delete('surveys/{id}', [SurveyController::class, 'destroy'])->whereNumber('id');
        Route::post('surveys/{id}/activate', [SurveyController::class, 'activate'])->whereNumber('id');
        Route::post('surveys/{id}/deactivate', [SurveyController::class, 'deactivate'])->whereNumber('id');
    });
    Route::put('admin/companies/{company}/number-limit', [NumberController::class, 'setLimit'])->middleware('superadmin')->whereNumber('company');
    Route::put('admin/companies/{company}/node-limit', [FlowController::class, 'setNodeLimit'])->middleware('superadmin')->whereNumber('company');
});
