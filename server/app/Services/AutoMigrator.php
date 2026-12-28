<?php

namespace App\Services;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Runs pending migrations automatically on the first HTTP request after a
 * fresh cPanel extract (and once more when new migration files arrive via
 * self-update), so no manual Terminal step is needed.
 *
 * A flag file in storage/app records the hash of the migration files that
 * were applied; matching hash = skip without touching the database. A file
 * lock serializes concurrent first requests.
 */
class AutoMigrator
{
    public function ensureMigrated(): void
    {
        if (! config('auto-migrate.enabled', true)) {
            return;
        }

        $hash = $this->migrationsHash();

        if ($this->flagMatches($hash)) {
            return;
        }

        $lockPath = (string) config('auto-migrate.lock_path');
        $this->ensureDirectory(dirname($lockPath));

        $lock = @fopen($lockPath, 'c');
        if ($lock === false) {
            throw new RuntimeException("Auto-migrate cannot open lock file: {$lockPath}");
        }

        try {
            if (! flock($lock, LOCK_EX)) {
                throw new RuntimeException('Auto-migrate cannot acquire the migration lock.');
            }

            // Another request may have finished while we waited.
            if ($this->flagMatches($hash)) {
                return;
            }

            $exitCode = Artisan::call('migrate', ['--force' => true]);
            if ($exitCode !== 0) {
                throw new RuntimeException('Auto-migrate failed: '.trim(Artisan::output()));
            }

            // Idempotent plans/feature-flags seed for first install.
            $exitCode = Artisan::call('db:seed', ['--force' => true]);
            if ($exitCode !== 0) {
                throw new RuntimeException('Auto-migrate seeding failed: '.trim(Artisan::output()));
            }

            $this->writeFlag($hash);
            Log::info('Auto-migrate applied pending migrations.', ['hash' => $hash]);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    public function migrationsHash(): string
    {
        $path = (string) config('auto-migrate.migrations_path');
        $files = glob(rtrim($path, '/\\').'/*.php') ?: [];
        sort($files);

        $context = hash_init('sha256');
        foreach ($files as $file) {
            hash_update($context, basename($file));
            hash_update_file($context, $file);
        }

        return hash_final($context);
    }

    private function flagMatches(string $hash): bool
    {
        $flagPath = (string) config('auto-migrate.flag_path');
        if (! is_file($flagPath)) {
            return false;
        }

        $decoded = json_decode((string) @file_get_contents($flagPath), true);

        return is_array($decoded) && hash_equals($hash, (string) ($decoded['hash'] ?? ''));
    }

    private function writeFlag(string $hash): void
    {
        $flagPath = (string) config('auto-migrate.flag_path');
        $this->ensureDirectory(dirname($flagPath));

        $payload = json_encode([
            'hash' => $hash,
            'migrated_at' => now()->toIso8601String(),
        ], JSON_PRETTY_PRINT)."\n";

        if (@file_put_contents($flagPath, $payload, LOCK_EX) === false) {
            throw new RuntimeException("Auto-migrate cannot write flag file: {$flagPath}");
        }
    }

    private function ensureDirectory(string $directory): void
    {
        if (! is_dir($directory) && ! @mkdir($directory, 0775, true) && ! is_dir($directory)) {
            throw new RuntimeException("Auto-migrate cannot create directory: {$directory}");
        }
    }
}
