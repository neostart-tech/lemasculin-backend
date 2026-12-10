<?php

use App\Http\Controllers\Admin\OpeningHoursController;
use App\Http\Controllers\Admin\ProductController;
use App\Http\Controllers\Admin\ReservationController;
use App\Http\Controllers\Admin\ServiceController;
use App\Http\Controllers\Admin\SettingsController;
use App\Http\Controllers\Public\BookingController;
use App\Http\Controllers\Public\StockController;
use Illuminate\Support\Facades\Route;

// Public : boutique, soins, horaires, créneaux, réservation, infos du site, zones de livraison.
Route::get('stock', StockController::class);
Route::prefix('public')->group(function () {
    Route::get('services', [BookingController::class, 'services']);
    Route::get('opening-hours', [BookingController::class, 'openingHours']);
    Route::get('slots', [BookingController::class, 'slots'])->middleware('throttle:60,1');
    Route::post('reservations', [BookingController::class, 'reserve'])->middleware('throttle:10,1');
    Route::get('site', [BookingController::class, 'site']);
    Route::get('delivery-zones', [BookingController::class, 'zones']);
});

// Admin : équipe (gérant + employés).
Route::prefix('admin')->middleware(['auth:sanctum', 'role:admin,employee'])->group(function () {
    Route::get('products', [ProductController::class, 'index']);
    Route::post('products', [ProductController::class, 'store']);
    Route::get('products/{id}', [ProductController::class, 'show'])->whereNumber('id');
    Route::patch('products/{id}', [ProductController::class, 'update'])->whereNumber('id');
    Route::patch('products/{id}/stock', [ProductController::class, 'stock'])->whereNumber('id');

    Route::get('services', [ServiceController::class, 'index']);
    Route::post('services', [ServiceController::class, 'store']);
    Route::get('services/{id}', [ServiceController::class, 'show'])->whereNumber('id');
    Route::patch('services/{id}', [ServiceController::class, 'update'])->whereNumber('id');

    Route::get('opening-hours', [OpeningHoursController::class, 'index']);
    Route::get('closed-days', [OpeningHoursController::class, 'closedIndex']);

    Route::get('reservations', [ReservationController::class, 'index']);
    Route::post('reservations', [ReservationController::class, 'store']);
    Route::get('reservations/{id}', [ReservationController::class, 'show'])->whereNumber('id');
    Route::patch('reservations/{id}', [ReservationController::class, 'update'])->whereNumber('id');

    Route::get('site', [SettingsController::class, 'siteShow']);
    Route::get('client-badges', [SettingsController::class, 'badgesShow']);
    Route::get('delivery-zones', [SettingsController::class, 'zonesShow']);

    // Gérant seulement.
    Route::middleware('role:admin')->group(function () {
        Route::delete('products/{id}', [ProductController::class, 'destroy'])->whereNumber('id');
        Route::delete('services/{id}', [ServiceController::class, 'destroy'])->whereNumber('id');
        Route::put('opening-hours', [OpeningHoursController::class, 'update']);
        Route::post('closed-days', [OpeningHoursController::class, 'closedStore']);
        Route::delete('closed-days/{id}', [OpeningHoursController::class, 'closedDestroy'])->whereNumber('id');
        Route::put('site', [SettingsController::class, 'siteUpdate']);
        Route::put('client-badges', [SettingsController::class, 'badgesUpdate']);
        Route::put('delivery-zones', [SettingsController::class, 'zonesUpdate']);
    });
});
