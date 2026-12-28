<?php

use App\Http\Controllers\Web\ShareController;
use Illuminate\Support\Facades\Route;

Route::get('/share/{slug}', [ShareController::class, 'show'])
    ->where('slug', '[A-Za-z0-9-]+')->name('share.view');
Route::post('/share/{slug}/unlock', [ShareController::class, 'unlock'])
    ->where('slug', '[A-Za-z0-9-]+')->name('share.unlock');
