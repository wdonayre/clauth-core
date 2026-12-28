<?php

use CLBrain\Laravel\SetupController;
use Illuminate\Support\Facades\Route;

// clbrain/laravel 0.3.0 setup call. Loaded only when CLBRAIN_SETUP_KEY is set.
Route::post('clbrain/setup', SetupController::class);
Route::get('clbrain/accounts', SetupController::class);
