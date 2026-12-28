<?php

use App\Http\Controllers\Web\AuthController;
use App\Http\Controllers\Web\DashboardController;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

Route::get('/', fn () => Inertia::render('Landing'))->name('home');

Route::middleware('guest')->group(function () {
    Route::get('/login', [AuthController::class, 'showLogin'])->name('login');
    Route::post('/login', [AuthController::class, 'login']);
    Route::get('/signup', [AuthController::class, 'showSignup'])->name('signup');
    Route::post('/signup', [AuthController::class, 'signup']);
});

Route::middleware('auth')->group(function () {
    Route::post('/logout', [AuthController::class, 'logout'])->name('logout');
    Route::get('/app', [DashboardController::class, 'index'])->name('app');
    Route::post('/app/spaces', [DashboardController::class, 'storeSpace']);
    Route::post('/app/collections', [DashboardController::class, 'storeCollection']);
    Route::post('/app/groups', [DashboardController::class, 'storeGroup']);
    Route::post('/app/items', [DashboardController::class, 'storeItem']);
});

// Phase 2+ web route modules.
foreach (glob(__DIR__.'/web-*.php') ?: [] as $phaseRouteFile) {
    require $phaseRouteFile;
}
