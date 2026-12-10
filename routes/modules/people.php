<?php

use App\Http\Controllers\Admin\AccountsController;
use App\Http\Controllers\Admin\ClientsController;
use App\Http\Controllers\Admin\InvoicesController;
use App\Http\Controllers\Admin\PackagesController;
use App\Http\Controllers\Admin\ReferralTiersController;
use App\Http\Controllers\Admin\ReportsController;
use App\Http\Controllers\Admin\SubscriptionsController;
use App\Http\Controllers\Admin\UsersController;
use App\Http\Controllers\Admin\VisitsController;
use App\Http\Controllers\Public\PublicPackagesController;
use Illuminate\Support\Facades\Route;

Route::prefix('public')->group(function () {
    Route::get('packages', [PublicPackagesController::class, 'packages']);
    Route::get('club', [PublicPackagesController::class, 'club']);
});

Route::prefix('admin')->middleware(['auth:sanctum', 'role:admin,employee'])->group(function () {
    // Équipe et gérant.
    Route::get('clients', [ClientsController::class, 'index']);
    Route::post('clients', [ClientsController::class, 'store']);
    Route::get('clients/{id}', [ClientsController::class, 'show'])->whereNumber('id');
    Route::patch('clients/{id}', [ClientsController::class, 'update'])->whereNumber('id');
    Route::get('clients/{id}/referral', [ClientsController::class, 'referral'])->whereNumber('id');

    Route::get('referral-tiers', [ReferralTiersController::class, 'index']);

    Route::get('visits', [VisitsController::class, 'index']);
    Route::post('visits', [VisitsController::class, 'store']);

    // Employé : seulement les abonnements en cours d'un client (règle appliquée dans le contrôleur).
    Route::get('subscriptions', [SubscriptionsController::class, 'index']);

    // Gérant seulement.
    Route::middleware('role:admin')->group(function () {
        Route::get('users', [UsersController::class, 'index']);
        Route::post('users', [UsersController::class, 'store']);
        Route::patch('users/{id}', [UsersController::class, 'update'])->whereNumber('id');
        Route::delete('users/{id}', [UsersController::class, 'destroy'])->whereNumber('id');

        Route::post('referral-tiers', [ReferralTiersController::class, 'store']);
        Route::put('referral-tiers/{id}', [ReferralTiersController::class, 'update'])->whereNumber('id');
        Route::delete('referral-tiers/{id}', [ReferralTiersController::class, 'destroy'])->whereNumber('id');

        Route::delete('visits/{id}', [VisitsController::class, 'destroy'])->whereNumber('id');

        Route::get('packages', [PackagesController::class, 'index']);
        Route::post('packages', [PackagesController::class, 'store']);
        Route::get('packages/{id}', [PackagesController::class, 'show'])->whereNumber('id');
        Route::patch('packages/{id}', [PackagesController::class, 'update'])->whereNumber('id');
        Route::delete('packages/{id}', [PackagesController::class, 'destroy'])->whereNumber('id');

        Route::post('subscriptions', [SubscriptionsController::class, 'store']);
        Route::get('subscriptions/{id}', [SubscriptionsController::class, 'show'])->whereNumber('id');
        Route::patch('subscriptions/{id}', [SubscriptionsController::class, 'update'])->whereNumber('id');
        Route::post('subscriptions/{id}/cancel', [SubscriptionsController::class, 'cancel'])->whereNumber('id');

        Route::get('reports', [ReportsController::class, 'show']);

        Route::get('invoices', [InvoicesController::class, 'index']);
        Route::post('invoices', [InvoicesController::class, 'store']);
        Route::get('invoices/{id}', [InvoicesController::class, 'show'])->whereNumber('id');
        Route::post('invoices/{id}/payment', [InvoicesController::class, 'pay'])->whereNumber('id');
        Route::post('invoices/{id}/cancel', [InvoicesController::class, 'cancel'])->whereNumber('id');

        Route::get('accounts', [AccountsController::class, 'index']);
        Route::patch('accounts/{id}', [AccountsController::class, 'update'])->whereNumber('id');
        Route::post('accounts/{id}/link', [AccountsController::class, 'link'])->whereNumber('id');
        Route::delete('accounts/{id}/link', [AccountsController::class, 'unlink'])->whereNumber('id');
        Route::post('accounts/{id}/password-reset', [AccountsController::class, 'passwordReset'])->whereNumber('id');
        Route::get('clients/{id}/accounts', [ClientsController::class, 'accounts'])->whereNumber('id');
    });
});
