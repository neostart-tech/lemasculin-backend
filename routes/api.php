<?php

use App\Http\Controllers\Auth\AuthController;
use Illuminate\Support\Facades\Route;

/*
 * API Le Masculin — contrat du front (Nuxt) : /auth, /public, /me, /admin, /orders, /stock.
 * Les routes de chaque domaine sont dans routes/modules/*.php.
 */

Route::prefix('auth')->group(function () {
    Route::post('login', [AuthController::class, 'login'])->middleware('throttle:10,1');
    Route::post('register', [AuthController::class, 'register'])->middleware('throttle:10,1');
    Route::post('forgot-password', [AuthController::class, 'forgotPassword'])->middleware('throttle:5,1');
    Route::post('reset-password', [AuthController::class, 'resetPassword'])->middleware('throttle:10,1');
    Route::middleware('auth:sanctum')->group(function () {
        Route::get('me', [AuthController::class, 'me']);
        Route::post('logout', [AuthController::class, 'logout']);
    });
});

foreach (['catalogue_content', 'catalogue', 'people', 'shop', 'me'] as $module) {
    $file = __DIR__."/modules/{$module}.php";
    if (is_file($file)) {
        require $file;
    }
}
