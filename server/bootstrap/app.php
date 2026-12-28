<?php

use App\Http\Middleware\AutoMigrate;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // First, before session/cache: auto-run pending migrations on a
        // fresh cPanel extract (no manual Terminal migrate step).
        $middleware->prepend(AutoMigrate::class);
        // Web UI is the old SPA under /web/* (routes/web.php); the former
        // Inertia pages are no longer routed, so no Inertia middleware.
        $middleware->redirectGuestsTo('/web/login');
        $middleware->redirectUsersTo('/web/app');
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
