<?php

use App\Http\Controllers\Me\OverviewController;
use Illuminate\Support\Facades\Route;

Route::prefix('me')->middleware(['auth:sanctum', 'role:client'])->group(function () {
    Route::get('overview', [OverviewController::class, 'show']);
    Route::get('invoices/{id}', [OverviewController::class, 'invoice'])->whereNumber('id');
});
