<?php

use App\Http\Controllers\Admin\OrdersController as AdminOrders;
use App\Http\Controllers\Me\AddressesController;
use App\Http\Controllers\Me\OrdersController;
use App\Http\Controllers\Me\ProfileController;
use App\Http\Controllers\Payments\FakePageController;
use App\Http\Controllers\Payments\WebhookController;
use Illuminate\Support\Facades\Route;

// Webhooks des prestataires (authentifiés par signature, pas par jeton) et page de simulation.
Route::post('webhooks/payments/{driver}', [WebhookController::class, 'handle'])->where('driver', '[a-z0-9_-]+');
Route::get('dev/payments/{reference}', [FakePageController::class, 'show']);
Route::post('dev/payments/{reference}', [FakePageController::class, 'settle']);

Route::middleware(['auth:sanctum', 'role:client'])->group(function () {
    Route::post('orders', [OrdersController::class, 'store'])->middleware('throttle:30,1');
    Route::prefix('me')->group(function () {
        Route::get('orders', [OrdersController::class, 'index']);
        Route::get('orders/{id}', [OrdersController::class, 'show'])->whereNumber('id');
        Route::post('orders/{id}/cancel', [OrdersController::class, 'cancel'])->whereNumber('id');
        Route::post('orders/{id}/pay', [OrdersController::class, 'pay'])->whereNumber('id');
        Route::get('addresses', [AddressesController::class, 'index']);
        Route::post('addresses', [AddressesController::class, 'store']);
        Route::put('addresses/{id}', [AddressesController::class, 'update'])->whereNumber('id');
        Route::delete('addresses/{id}', [AddressesController::class, 'destroy'])->whereNumber('id');
    });
});

Route::middleware(['auth:sanctum', 'role:admin,employee,client'])->prefix('me')->group(function () {
    Route::patch('/', [ProfileController::class, 'update']);
    Route::put('password', [ProfileController::class, 'password']);
});

Route::prefix('admin')->middleware(['auth:sanctum', 'role:admin,employee'])->group(function () {
    Route::get('orders', [AdminOrders::class, 'index']);
    Route::get('orders/{id}', [AdminOrders::class, 'show'])->whereNumber('id');
    Route::post('orders/{id}/status', [AdminOrders::class, 'status'])->whereNumber('id');
    Route::patch('orders/{id}', [AdminOrders::class, 'update'])->whereNumber('id')->middleware('role:admin');
});
