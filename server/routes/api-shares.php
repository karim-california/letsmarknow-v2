<?php

use App\Http\Controllers\Api\PublicShareController;
use App\Http\Controllers\Api\ShareController;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function () {
    // Public share access. Session middleware (without CSRF, which is a
    // web-group concern) so unlock can set a session flag for contents.
    Route::middleware([EncryptCookies::class, AddQueuedCookiesToResponse::class, StartSession::class])
        ->group(function () {
            Route::get('/public/shares/{slug}', [PublicShareController::class, 'show'])
                ->where('slug', '[A-Za-z0-9-]+')->name('public-shares.show');
            Route::post('/public/shares/{slug}/unlock', [PublicShareController::class, 'unlock'])
                ->where('slug', '[A-Za-z0-9-]+')->name('public-shares.unlock');
            Route::get('/public/shares/{slug}/contents', [PublicShareController::class, 'contents'])
                ->where('slug', '[A-Za-z0-9-]+')->name('public-shares.contents');
            Route::post('/public/shares/{slug}/click', [PublicShareController::class, 'click'])
                ->where('slug', '[A-Za-z0-9-]+')->name('public-shares.click');
        });

    Route::middleware('auth:sanctum')->group(function () {
        Route::post('/shares/publish', [ShareController::class, 'publish'])->name('shares.publish');
        Route::post('/shares/{share}/revoke', [ShareController::class, 'revoke'])->name('shares.revoke');
        Route::post('/shares/{share}/rotate-slug', [ShareController::class, 'rotateSlug'])->name('shares.rotate-slug');
        Route::apiResource('shares', ShareController::class);
    });
});
