<?php

namespace App\Modules\BaileysButtons;

use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

class BaileysButtonsServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Route::middleware('api')->prefix('api')->group(__DIR__ . '/Routes/api.php');
    }
}
