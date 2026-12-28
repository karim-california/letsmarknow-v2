<?php

use App\Http\Controllers\Web\WebAppController;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Web routes: old web UI SPA
|--------------------------------------------------------------------------
|
| Visitors get the old src/web SPA, built into public/webapp/ at deploy
| time and served here under /web and /web/* (SPA fallback). The SPA
| talks to the same-origin /api/v1, so there are no POST web endpoints.
|
| The former Inertia web UI is no longer routed: routes/web-*.php and
| the App\Http\Controllers\Web\* Inertia controllers / resources/js
| pages stay in the repo unused (kept for reference, not loaded here).
| The pre-SPA top-level paths below redirect to their /web equivalents
| so old links keep working.
|
*/

// Redirect preserving the query string (e.g. /app?spaceId=...).
$redirectTo = fn (string $to) => fn (Request $request): RedirectResponse => redirect(
    $to.($request->getQueryString() ? '?'.$request->getQueryString() : '')
);

Route::get('/', $redirectTo('/web'))->name('home');

foreach ([
    '/login' => '/web/login',
    '/signup' => '/web/signup',
    '/app' => '/web/app',
    '/account' => '/web/account',
    '/billing' => '/web/billing',
    '/team' => '/web/team',
    '/settings' => '/web/settings',
    '/import-export' => '/web/import-export',
    '/help' => '/web/help',
    '/download' => '/web/download',
] as $from => $to) {
    Route::get($from, $redirectTo($to))->name(trim($from, '/'));
}

Route::get('/share/{slug}', fn (Request $request, string $slug): RedirectResponse => redirect(
    '/web/share/'.rawurlencode($slug)
    .($request->getQueryString() ? '?'.$request->getQueryString() : '')
))->name('share.view');

Route::get('/invite/{token}', fn (Request $request, string $token): RedirectResponse => redirect(
    '/web/invite/'.rawurlencode($token)
    .($request->getQueryString() ? '?'.$request->getQueryString() : '')
))->name('invite.show');

// SPA entry + fallback. Static build assets live under public/webapp/
// (vite base /webapp/) and are served as files, never through here;
// /api/v1/* is routed separately and never falls into this fallback.
Route::get('/web', WebAppController::class)->name('webapp');
Route::get('/web/{any}', WebAppController::class)
    ->where('any', '.*')
    ->name('webapp.fallback');
