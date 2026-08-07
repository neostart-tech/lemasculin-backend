<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
*/

// Public routes
Route::post('/auth/login', 'App\Http\Controllers\Auth\AuthController@login')
    ->middleware('throttle:auth-login');
Route::post('/auth/forgot-password', 'App\Http\Controllers\Auth\AuthController@forgotPassword')
    ->middleware('throttle:auth-recovery');
Route::post('/auth/reset-password', 'App\Http\Controllers\Auth\AuthController@resetPassword')
    ->middleware('throttle:auth-recovery');

// Semoa Callback (Public)
Route::post('/paiements/callback', 'App\Http\Controllers\Paiements\PaiementController@callback');

// Web Reservations (Public)
Route::post('/public/reservations', 'App\Http\Controllers\PublicReservationController@store');
Route::get('/public/slots', 'App\Http\Controllers\PublicReservationController@getSlots');
Route::get(
    '/public/reservation-settings',
    'App\\Http\\Controllers\\ReservationDepositSettingsController@publicShow'
);

// Protected routes
Route::middleware(['auth:sanctum', 'activeuser'])->group(function () {
    // Auth
    Route::get('/auth/me', 'App\Http\Controllers\Auth\AuthController@me');
    Route::post('/auth/logout', 'App\Http\Controllers\Auth\AuthController@logout');
    
    // Espace Client
    Route::middleware('checkrole:client')->group(function () {
        Route::get(
            '/client/reservations',
            'App\\Http\\Controllers\\ClientDashboardController@reservations'
        );
        Route::post(
            '/client/reservations/{reservation}/reschedule',
            'App\\Http\\Controllers\\ClientDashboardController@reschedule'
        );
    });

    // Admin/Manager only
    Route::middleware('checkrole:admin,manager')->group(function () {
        Route::get('/stats/dashboard', 'App\Http\Controllers\StatController@dashboard');
        Route::get('/reports', 'App\Http\Controllers\ReportController@index');
        Route::post('/reports/generate', 'App\Http\Controllers\ReportController@generate');
        Route::get(
            '/salon/reservation-settings',
            'App\\Http\\Controllers\\ReservationDepositSettingsController@show'
        );
        Route::put(
            '/salon/reservation-settings',
            'App\\Http\\Controllers\\ReservationDepositSettingsController@update'
        );
        Route::get(
            '/employees/{employee}/availability',
            'App\\Http\\Controllers\\EmployeeAvailabilityController@show'
        );
        Route::put(
            '/employees/{employee}/services',
            'App\\Http\\Controllers\\EmployeeAvailabilityController@updateServices'
        );
        Route::put(
            '/employees/{employee}/working-hours',
            'App\\Http\\Controllers\\EmployeeAvailabilityController@updateWorkingHours'
        );
        Route::get(
            '/employees/{employee}/unavailabilities',
            'App\\Http\\Controllers\\EmployeeAvailabilityController@indexUnavailabilities'
        );
        Route::post(
            '/employees/{employee}/unavailabilities',
            'App\\Http\\Controllers\\EmployeeAvailabilityController@storeUnavailability'
        );
        Route::delete(
            '/employees/{employee}/unavailabilities/{unavailability}',
            'App\\Http\\Controllers\\EmployeeAvailabilityController@destroyUnavailability'
        );
        Route::apiResource('employees', 'App\Http\Controllers\EmployeeController');
        Route::post('/permissions', 'App\Http\Controllers\PermissionController@store');
        Route::get('/daily-accounts', 'App\Http\Controllers\DailyAccountController@index');
        Route::post('/daily-accounts/close/{dailyAccount}', 'App\Http\Controllers\DailyAccountController@close');
        
        Route::apiResource('users', 'App\Http\Controllers\UserController');
    });

    // Everyone
    Route::apiResource('clients', 'App\Http\Controllers\ClientController');
    Route::apiResource('client-categories', 'App\Http\Controllers\ClientCategoryController');
    Route::apiResource('product-categories', 'App\Http\Controllers\ProductCategoryController');
    Route::apiResource('service-categories', 'App\Http\Controllers\ServiceCategoryController');
    Route::apiResource('services', 'App\Http\Controllers\ServiceController');
    
    // Semoa Gateways
    Route::get('/gateways', 'App\Http\Controllers\gateways\GatewayController@index');

    // Reservations
    Route::middleware('checkrole:admin,manager')->group(function () {
        Route::get(
            '/reservations',
            'App\Http\Controllers\ReservationController@index'
        );
        Route::post(
            '/reservations',
            'App\Http\Controllers\ReservationController@store'
        );
        Route::get(
            '/reservations/{reservation}',
            'App\Http\Controllers\ReservationController@show'
        );
        Route::post(
            '/reservations/{reservation}/traiter',
            'App\Http\Controllers\ReservationController@updateStatus'
        );
        Route::post(
            '/reservations/{reservation}/reschedule',
            'App\Http\Controllers\ReservationController@reschedule'
        );
    });
    
    // Commandes (Articles)
    Route::get('/commandes', 'App\Http\Controllers\commandes\CommandeController@index');
    Route::post('/commandes', 'App\Http\Controllers\commandes\CommandeController@store');
    Route::get('/commandes/{id}', 'App\Http\Controllers\commandes\CommandeController@show');
    
    Route::apiResource('subscription-plans', 'App\Http\Controllers\SubscriptionPlanController');
    Route::apiResource('subscriptions', 'App\Http\Controllers\SubscriptionController');
    Route::post('/subscriptions/{subscription}/cancel', 'App\Http\Controllers\SubscriptionController@cancel');

    Route::middleware('checkrole:admin,manager')
        ->group(function () {
            Route::apiResource(
                'payments',
                'App\Http\Controllers\Paiements\PaiementController'
            )->only(['index', 'store', 'show']);
        });
    Route::post('/daily-accounts', 'App\Http\Controllers\DailyAccountController@store');

    Route::get('/alerts', 'App\Http\Controllers\AlertController@index');
    Route::post('/alerts/{alert}/read', 'App\Http\Controllers\AlertController@markAsRead');
    Route::post('/alerts/read-all', 'App\Http\Controllers\AlertController@markAllAsRead');

    Route::get('/notifications', 'App\Http\Controllers\NotificationController@index');
    Route::post('/notifications/{id}/read', 'App\Http\Controllers\NotificationController@markAsRead');

    Route::apiResource('stock', 'App\Http\Controllers\StockController');
    Route::post('/stock/move', 'App\Http\Controllers\StockController@move');
    
    Route::get('/referrals', 'App\Http\Controllers\ReferralController@index');
    Route::post('/referrals', 'App\Http\Controllers\ReferralController@store');
    Route::post('/referrals/{referral}/convert', 'App\Http\Controllers\ReferralController@convert');

    Route::get('/site/settings/{group?}', 'App\Http\Controllers\SiteController@settings');
    Route::post('/site/settings', 'App\Http\Controllers\SiteController@updateSetting');
    
    // Pages Statiques (CMS)
    Route::apiResource('site-pages', 'App\Http\Controllers\SitePageController');
    Route::apiResource('testimonials', 'App\Http\Controllers\TestimonialController');
    Route::apiResource('posts', 'App\Http\Controllers\PostController');
});
