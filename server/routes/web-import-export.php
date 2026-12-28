<?php

use App\Http\Controllers\Web\ImportExportController;
use Illuminate\Support\Facades\Route;

// Import/export web UI. Loaded by routes/web.php (glob web-*.php).
Route::middleware('auth')->group(function () {
    Route::get('/import-export', [ImportExportController::class, 'index'])->name('import-export');
    Route::post('/import-export/preview', [ImportExportController::class, 'preview']);
    Route::post('/import-export/commit', [ImportExportController::class, 'commit']);
    Route::get('/import-export/download', [ImportExportController::class, 'download']);
});
