<?php

use App\Http\Controllers\Api\AccountController;
use App\Http\Controllers\Api\BillingController;
use App\Http\Controllers\Api\BugReportController;
use App\Http\Controllers\Api\FeatureFlagController;
use App\Http\Controllers\Api\GoogleAuthController;
use App\Http\Controllers\Api\MemberController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function () {
    Route::post('/auth/google', [GoogleAuthController::class, 'store']);

    Route::middleware('auth:sanctum')->group(function () {
        // Members and invites
        Route::get('/organizations/{organization}/members', [MemberController::class, 'index']);
        Route::patch('/organizations/{organization}/members/{userId}', [MemberController::class, 'updateRole']);
        Route::delete('/organizations/{organization}/members/{userId}', [MemberController::class, 'destroy']);
        Route::post('/organizations/{organization}/leave', [MemberController::class, 'leave']);
        Route::get('/organizations/{organization}/invites', [MemberController::class, 'invites']);
        Route::post('/organizations/{organization}/invites', [MemberController::class, 'storeInvite']);
        Route::delete('/organizations/{organization}/invites/{inviteId}', [MemberController::class, 'destroyInvite']);
        Route::post('/invites/accept', [MemberController::class, 'acceptInvite']);

        // Account
        Route::get('/account', [AccountController::class, 'show']);
        Route::patch('/account', [AccountController::class, 'update']);
        Route::post('/account/password', [AccountController::class, 'updatePassword']);

        // Feature flags
        Route::get('/flags', [FeatureFlagController::class, 'index']);
        Route::post('/flags/evaluate', [FeatureFlagController::class, 'evaluateKeys']);

        // Bug reports
        Route::post('/bug-reports', [BugReportController::class, 'store']);
        Route::get('/bug-reports', [BugReportController::class, 'index']);
        Route::get('/bug-reports/{bugReport}', [BugReportController::class, 'show']);

        // Billing (honest: no provider is integrated yet, no fake checkout)
        Route::get('/billing/plans', [BillingController::class, 'plans']);
        Route::get('/billing/entitlements', [BillingController::class, 'entitlements']);
        Route::post('/billing/checkout', [BillingController::class, 'checkout']);
        Route::post('/billing/license/redeem', [BillingController::class, 'redeemLicense']);
    });
});
