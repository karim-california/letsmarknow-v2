<?php

use App\Http\Controllers\Api\ImportExportController;
use Illuminate\Support\Facades\Route;

// Import/export API. Loaded by routes/api.php (glob api-*.php), so these
// routes live under /api/v1/... like the rest of the API.
Route::prefix('v1')->middleware('auth:sanctum')->group(function () {
    Route::post('/import/preview', [ImportExportController::class, 'preview']);
    Route::post('/import/commit', [ImportExportController::class, 'commit']);
    Route::get('/export', [ImportExportController::class, 'export']);
    Route::post('/export', [ImportExportController::class, 'export']);
});
