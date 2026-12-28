<?php

use App\Http\Controllers\Api\BulkItemController;
use App\Http\Controllers\Api\HistoryController;
use App\Http\Controllers\Api\MindmapLayoutController;
use App\Http\Controllers\Api\NextItemController;
use App\Http\Controllers\Api\SearchController;
use App\Http\Controllers\Api\SessionSaveController;
use App\Http\Controllers\Api\TagController;
use App\Http\Controllers\Api\TrashController;
use Illuminate\Support\Facades\Route;

// Workspace APIs: history/trash, next queue, search, bulk, session save, tags, mindmap.
Route::prefix('v1')->middleware('auth:sanctum')->group(function () {
    // History + undo/redo
    Route::get('/history', [HistoryController::class, 'index']);
    Route::get('/history/{id}', [HistoryController::class, 'show']);
    Route::post('/history/{id}/undo', [HistoryController::class, 'undo']);
    Route::post('/history/{id}/redo', [HistoryController::class, 'redo']);

    // Trash
    Route::get('/trash', [TrashController::class, 'index']);
    Route::post('/trash/empty', [TrashController::class, 'empty']);
    Route::post('/trash/{type}/{id}/restore', [TrashController::class, 'restore']);
    Route::delete('/trash/{type}/{id}', [TrashController::class, 'destroy']);

    // Next queue (static segments before {id})
    Route::get('/next-items', [NextItemController::class, 'index']);
    Route::post('/next-items', [NextItemController::class, 'store']);
    Route::post('/next-items/clear-completed', [NextItemController::class, 'clearCompleted']);
    Route::post('/next-items/reorder', [NextItemController::class, 'reorder']);
    Route::get('/next-items/poll', [NextItemController::class, 'poll']);
    Route::get('/next-items/{id}', [NextItemController::class, 'show']);
    Route::match(['put', 'patch'], '/next-items/{id}', [NextItemController::class, 'update']);
    Route::delete('/next-items/{id}', [NextItemController::class, 'destroy']);
    Route::post('/next-items/{id}/complete', [NextItemController::class, 'complete']);

    // Search, bulk, session save
    Route::get('/search', [SearchController::class, 'index']);
    Route::post('/bulk/items', [BulkItemController::class, 'store']);
    Route::post('/sessions/save/preview', [SessionSaveController::class, 'preview']);
    Route::post('/sessions/save', [SessionSaveController::class, 'store']);

    // Tags + item tag attach/detach
    Route::get('/tags', [TagController::class, 'index']);
    Route::post('/tags', [TagController::class, 'store']);
    Route::get('/tags/{id}', [TagController::class, 'show']);
    Route::match(['put', 'patch'], '/tags/{id}', [TagController::class, 'update']);
    Route::delete('/tags/{id}', [TagController::class, 'destroy']);
    Route::post('/items/{id}/tags', [TagController::class, 'attach']);
    Route::delete('/items/{id}/tags/{tagId}', [TagController::class, 'detach']);

    // Mindmap layout
    Route::get('/mindmap-layout', [MindmapLayoutController::class, 'show']);
    Route::match(['put', 'post'], '/mindmap-layout', [MindmapLayoutController::class, 'update']);
});
