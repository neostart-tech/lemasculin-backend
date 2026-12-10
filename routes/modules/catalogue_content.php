<?php

use App\Http\Controllers\Admin\ArticleController as AdminArticleController;
use App\Http\Controllers\Admin\ContactMessageController;
use App\Http\Controllers\Admin\GalleryPhotoController;
use App\Http\Controllers\Admin\MediaController;
use App\Http\Controllers\Admin\ReviewController as AdminReviewController;
use App\Http\Controllers\Public\PublicArticleController;
use App\Http\Controllers\Public\PublicGalleryController;
use App\Http\Controllers\Public\PublicMessageController;
use App\Http\Controllers\Public\PublicReviewController;
use Illuminate\Support\Facades\Route;

// Site public : galerie, articles, avis, messages.
Route::prefix('public')->group(function () {
    Route::get('gallery', PublicGalleryController::class);
    Route::get('articles', [PublicArticleController::class, 'index']);
    Route::get('articles/{slug}', [PublicArticleController::class, 'show']);
    Route::get('reviews', [PublicReviewController::class, 'index']);
    Route::post('reviews', [PublicReviewController::class, 'store'])->middleware('throttle:5,1');
    Route::post('messages', [PublicMessageController::class, 'store'])->middleware('throttle:5,1');
});

Route::prefix('admin')->middleware(['auth:sanctum', 'role:admin,employee'])->group(function () {
    Route::post('media', [MediaController::class, 'store']);

    Route::get('gallery', [GalleryPhotoController::class, 'index']);
    Route::post('gallery', [GalleryPhotoController::class, 'store']);
    Route::patch('gallery/{id}', [GalleryPhotoController::class, 'update'])->whereNumber('id');

    Route::get('articles', [AdminArticleController::class, 'index']);
    Route::get('articles/{id}', [AdminArticleController::class, 'show'])->whereNumber('id');
    Route::post('articles', [AdminArticleController::class, 'store']);
    Route::patch('articles/{id}', [AdminArticleController::class, 'update'])->whereNumber('id');

    Route::get('reviews', [AdminReviewController::class, 'index']);
    Route::patch('reviews/{id}', [AdminReviewController::class, 'update'])->whereNumber('id');

    // Suppressions et messages des visiteurs : réservés au gérant.
    Route::middleware('role:admin')->group(function () {
        Route::delete('gallery/{id}', [GalleryPhotoController::class, 'destroy'])->whereNumber('id');
        Route::delete('articles/{id}', [AdminArticleController::class, 'destroy'])->whereNumber('id');
        Route::delete('reviews/{id}', [AdminReviewController::class, 'destroy'])->whereNumber('id');

        Route::get('messages', [ContactMessageController::class, 'index']);
        Route::patch('messages/{id}', [ContactMessageController::class, 'update'])->whereNumber('id');
        Route::delete('messages/{id}', [ContactMessageController::class, 'destroy'])->whereNumber('id');
    });
});
