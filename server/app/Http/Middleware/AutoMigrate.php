<?php

namespace App\Http\Middleware;

use App\Services\AutoMigrator;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Prepended globally so it runs before the session/cache middleware: on a
 * very first request the sessions/cache tables may not exist yet.
 */
class AutoMigrate
{
    public function __construct(private AutoMigrator $migrator) {}

    public function handle(Request $request, Closure $next): Response
    {
        try {
            $this->migrator->ensureMigrated();
        } catch (Throwable $e) {
            Log::error('Auto-migrate failed on first request.', [
                'message' => $e->getMessage(),
            ]);

            $message = 'LetsMarkNow is still setting up its database. '
                .'Please check the database settings in .env and reload this page.';

            if ($request->is('api/*') || $request->expectsJson()) {
                return response()->json([
                    'status' => 'error',
                    'is_success' => false,
                    'message' => $message,
                ], 503);
            }

            return response($message, 503, ['Content-Type' => 'text/plain; charset=UTF-8']);
        }

        return $next($request);
    }
}
