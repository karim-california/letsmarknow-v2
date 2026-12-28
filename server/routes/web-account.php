<?php

use App\Http\Controllers\Web\AccountController;
use App\Http\Controllers\Web\BillingController;
use App\Http\Controllers\Web\GoogleAuthController;
use App\Http\Controllers\Web\InviteController;
use App\Http\Controllers\Web\TeamController;
use Illuminate\Support\Facades\Route;

// Public: invite landing page (guest sees org + email, then logs in) and
// Google sign-in (verified server-side, then session login).
Route::get('/invite/{token}', [InviteController::class, 'show'])->name('invite.show');
Route::post('/auth/google', [GoogleAuthController::class, 'store'])->name('auth.google');

Route::middleware('auth')->group(function () {
    Route::get('/account', [AccountController::class, 'show'])->name('account');
    Route::patch('/account', [AccountController::class, 'update']);
    Route::post('/account/password', [AccountController::class, 'updatePassword']);

    Route::get('/settings', [AccountController::class, 'settings'])->name('settings');
    Route::patch('/settings', [AccountController::class, 'updateSettings']);
    Route::post('/settings', [AccountController::class, 'updateSettings']);

    Route::get('/team', [TeamController::class, 'index'])->name('team');
    Route::post('/team/invites', [TeamController::class, 'storeInvite']);
    Route::delete('/team/invites/{inviteId}', [TeamController::class, 'destroyInvite']);
    Route::patch('/team/members/{userId}', [TeamController::class, 'updateRole']);
    Route::delete('/team/members/{userId}', [TeamController::class, 'destroyMember']);
    Route::post('/team/leave', [TeamController::class, 'leave']);

    Route::get('/billing', [BillingController::class, 'index'])->name('billing');
    Route::post('/billing/redeem', [BillingController::class, 'redeem']);
    Route::post('/billing/checkout', [BillingController::class, 'checkout']);

    Route::post('/invite/{token}/accept', [InviteController::class, 'accept'])->name('invite.accept');
});
