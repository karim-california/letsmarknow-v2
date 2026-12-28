<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\CollectionController;
use App\Http\Controllers\Api\GroupController;
use App\Http\Controllers\Api\ItemController;
use App\Http\Controllers\Api\OrganizationController;
use App\Http\Controllers\Api\SelfUpdateController;
use App\Http\Controllers\Api\SpaceController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function () {
    Route::get('/health', function () {
        $db = 'ok';
        try {
            DB::connection()->getPdo();
        } catch (Throwable) {
            $db = 'unavailable';
        }
        return response()->json([
            'status' => $db === 'ok' ? 'ok' : 'degraded',
            'version' => config('app.version', '0.1.0'),
            'timestamp' => now()->toIso8601String(),
            'environment' => app()->environment(),
            'services' => ['database' => $db, 'cache' => config('cache.default')],
        ]);
    });

    // Self-update deploy endpoint (deploy-token auth, not Sanctum).
    Route::get('/system/self-update', [SelfUpdateController::class, 'status']);
    Route::post('/system/self-update', [SelfUpdateController::class, 'update']);

    Route::post('/auth/signup', [AuthController::class, 'signup']);
    Route::post('/auth/signin', [AuthController::class, 'signin']);

    Route::middleware('auth:sanctum')->group(function () {
        Route::post('/auth/signout', [AuthController::class, 'signout']);
        Route::get('/user', fn (Request $request) => response()->json(['data' => $request->user()]));

        Route::apiResource('organizations', OrganizationController::class);
        Route::apiResource('spaces', SpaceController::class);
        Route::apiResource('collections', CollectionController::class);
        Route::apiResource('groups', GroupController::class);
        Route::apiResource('items', ItemController::class);
    });
});

// Phase 2+ route modules (each file registers its own v1 prefix group).
foreach (glob(__DIR__.'/api-*.php') ?: [] as $phaseRouteFile) {
    require $phaseRouteFile;
}
