<?php

namespace App\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Throwable;
use ZipArchive;

/**
 * Protected self-update service for cPanel deployment.
 *
 * Matches the wp-exam auto-deploy contract, adapted to Laravel:
 * first upload is manual (zip extracted in cPanel, carrying the
 * bootstrap deploy-auth hash), then POST /api/v1/system/self-update
 * extracts a flat deploy zip over the server root while preserving
 * .env, storage/ (logs, sessions, deploy-auth.json) and any local
 * SQLite database, then runs migrations and clears caches.
 */
class SelfUpdateService
{
    /** Marker files a flat Laravel deploy zip must contain at its root. */
    public const REQUIRED_MARKERS = ['artisan', 'public/index.php', 'vendor/autoload.php'];

    private const MAX_ENTRIES = 30000;

    private const MAX_UNCOMPRESSED_BYTES = 500 * 1024 * 1024;

    public function root(): string
    {
        $root = config('deploy.root');

        return rtrim(is_string($root) && $root !== '' ? $root : base_path(), '/\\');
    }

    public function authFile(): string
    {
        $file = config('deploy.auth_file');

        return is_string($file) && $file !== ''
            ? $file
            : $this->root().'/storage/app/deploy-auth.json';
    }

    public function maxZipBytes(): int
    {
        return (int) config('deploy.max_zip_bytes', 100 * 1024 * 1024);
    }

    /** Bearer token or X-Deploy-Token header, like wp-exam. */
    public function extractToken(Request $request): string
    {
        $bearer = $request->bearerToken();
        if (is_string($bearer) && trim($bearer) !== '') {
            return trim($bearer);
        }

        return trim((string) $request->header('X-Deploy-Token', ''));
    }

    /**
     * Verify the request token against the SHA-256 hash in
     * storage/app/deploy-auth.json using constant-time comparison.
     * Fails closed when the auth file is missing or malformed.
     */
    public function isAuthorized(Request $request): bool
    {
        $token = $this->extractToken($request);

        if (strlen($token) < 16 || ! is_file($this->authFile())) {
            return false;
        }

        $config = json_decode((string) @file_get_contents($this->authFile()), true);

        if (! is_array($config)) {
            return false;
        }

        $expectedHash = strtolower(trim((string) ($config['token_sha256'] ?? '')));

        if (strlen($expectedHash) !== 64) {
            return false;
        }

        return hash_equals($expectedHash, hash('sha256', $token));
    }

    /** @return array<string, mixed> version.json contents, or [] when absent. */
    public function readVersionInfo(): array
    {
        $path = $this->root().'/version.json';

        if (! is_file($path)) {
            return [];
        }

        $decoded = json_decode((string) (@file_get_contents($path) ?: '{}'), true);

        return is_array($decoded) ? $decoded : [];
    }

    /** No traversal, absolute, drive-letter or empty entry paths. */
    public static function isSafeEntryPath(string $entryName): bool
    {
        if ($entryName === '' || str_contains($entryName, "\0")) {
            return false;
        }

        if (str_starts_with($entryName, '/') || str_starts_with($entryName, '\\')) {
            return false;
        }

        if (preg_match('/^[A-Za-z]:/', $entryName) === 1) {
            return false;
        }

        foreach (explode('/', str_replace('\\', '/', $entryName)) as $segment) {
            if ($segment === '..') {
                return false;
            }
        }

        return true;
    }

    /** Strip leading ./ segments without eating a leading dotfile dot (.env). */
    public static function normalizeEntry(string $entryName): string
    {
        $normalized = str_replace('\\', '/', $entryName);
        while (str_starts_with($normalized, './')) {
            $normalized = substr($normalized, 2);
        }

        return $normalized;
    }

    /**
     * Entries never overwritten by an update: live .env, all of
     * storage/ (including deploy-auth.json), local SQLite databases
     * and compiled bootstrap cache.
     */
    public static function isProtectedEntry(string $entryName): bool
    {
        $normalized = self::normalizeEntry($entryName);

        if ($normalized === '.env' || $normalized === 'storage' || str_starts_with($normalized, 'storage/')) {
            return true;
        }

        if (str_starts_with($normalized, 'bootstrap/cache/')) {
            return true;
        }

        return str_starts_with($normalized, 'database/')
            && preg_match('/\.sqlite3?(-.*)?$/', $normalized) === 1;
    }

    /**
     * Validate and extract a flat deploy zip over the server root.
     * Nothing is extracted unless every entry path is safe and all
     * required marker files are present.
     *
     * @return array<string, mixed> wp-exam shaped result
     */
    public function applyZip(string $zipPath): array
    {
        if (! class_exists(ZipArchive::class)) {
            return $this->error('PHP ZipArchive extension is not enabled on this server.');
        }

        if (! is_file($zipPath)) {
            return $this->error('Uploaded zip file not found.');
        }

        $zip = new ZipArchive;
        if ($zip->open($zipPath) !== true) {
            return $this->error('Unable to open deployment zip archive.');
        }

        try {
            return $this->applyOpenZip($zip);
        } finally {
            $zip->close();
        }
    }

    /** @return array<string, mixed> */
    private function applyOpenZip(ZipArchive $zip): array
    {
        $entryCount = $zip->numFiles;

        if ($entryCount <= 0) {
            return $this->error('Deployment zip archive is empty.');
        }

        if ($entryCount > self::MAX_ENTRIES) {
            return $this->error('Deployment zip has too many entries.');
        }

        // Validate everything before extracting anything.
        $names = [];
        $uncompressed = 0;
        for ($i = 0; $i < $entryCount; $i++) {
            $name = (string) $zip->getNameIndex($i);
            $stat = $zip->statIndex($i);
            $uncompressed += (int) ($stat['size'] ?? 0);

            if (! self::isSafeEntryPath($name)) {
                return $this->error("Unsafe path in zip archive: {$name}");
            }

            if ($this->isSymlinkEntry($zip, $i)) {
                return $this->error("Unsafe symlink entry in zip archive: {$name}");
            }

            $names[] = self::normalizeEntry($name);
        }

        if ($uncompressed > self::MAX_UNCOMPRESSED_BYTES) {
            return $this->error('Deployment zip uncompressed size exceeds the limit.');
        }

        foreach (self::REQUIRED_MARKERS as $marker) {
            if (! in_array($marker, $names, true)) {
                return $this->error(
                    "Deployment zip is missing required file: {$marker}. "
                    .'Build a flat zip (deploy-cpanel --flat) so server contents sit at the zip root.'
                );
            }
        }

        $extracted = 0;
        $skippedProtected = 0;
        $root = $this->root();

        Artisan::call('down');
        try {
            for ($i = 0; $i < $entryCount; $i++) {
                $normalized = $names[$i];

                if ($normalized === '' || str_ends_with($normalized, '/')) {
                    continue;
                }

                if (self::isProtectedEntry($normalized)) {
                    $skippedProtected++;
                    continue;
                }

                $target = $root.'/'.$normalized;
                $parent = dirname($target);

                if (! is_dir($parent) && ! @mkdir($parent, 0755, true) && ! is_dir($parent)) {
                    return $this->error("Failed to create directory for: {$normalized}", $extracted, $skippedProtected);
                }

                $contents = $zip->getFromIndex($i);
                if ($contents === false || @file_put_contents($target, $contents) === false) {
                    return $this->error("Failed to write file: {$normalized}", $extracted, $skippedProtected);
                }

                $extracted++;
            }

            [$migrateOk, $migrateMessage] = $this->runMigrationsAndClearCaches();
        } finally {
            Artisan::call('up');
        }

        if (! $migrateOk) {
            return [
                'status' => 'error',
                'is_success' => false,
                'message' => 'Files extracted, but migrations failed: '.$migrateMessage,
                'extracted_count' => $extracted,
                'skipped_protected_count' => $skippedProtected,
                'skipped_data_count' => $skippedProtected,
                'migrate' => ['is_success' => false, 'message' => $migrateMessage],
                'version' => $this->readVersionInfo(),
            ];
        }

        return [
            'status' => 'success',
            'is_success' => true,
            'message' => 'Self-update applied successfully.',
            'extracted_count' => $extracted,
            'skipped_protected_count' => $skippedProtected,
            'skipped_data_count' => $skippedProtected,
            'migrate' => ['is_success' => true, 'message' => $migrateMessage],
            'version' => $this->readVersionInfo(),
        ];
    }

    /** @return array{0: bool, 1: string} */
    private function runMigrationsAndClearCaches(): array
    {
        try {
            $message = 'skipped (LMN_DEPLOY_RUN_MIGRATIONS off)';

            if (config('deploy.run_migrations', true)) {
                $exit = Artisan::call('migrate', ['--force' => true]);
                $output = trim(Artisan::output());
                $message = $output !== '' ? $output : 'migrate exit '.$exit;

                if ($exit !== 0) {
                    return [false, $message];
                }
            }

            foreach (['config:clear', 'route:clear', 'view:clear'] as $command) {
                Artisan::call($command);
            }

            return [true, $message];
        } catch (Throwable $e) {
            return [false, $e->getMessage()];
        }
    }

    private function isSymlinkEntry(ZipArchive $zip, int $index): bool
    {
        $opsys = 0;
        $attr = 0;
        if (! $zip->getExternalAttributesIndex($index, $opsys, $attr)) {
            return false;
        }

        // Unix file type 0120000 = symlink, stored in the high 16 bits.
        return $opsys === ZipArchive::OPSYS_UNIX
            && ((($attr >> 16) & 0170000) === 0120000);
    }

    /** @return array<string, mixed> */
    private function error(string $message, int $extracted = 0, int $skippedProtected = 0): array
    {
        return [
            'status' => 'error',
            'is_success' => false,
            'message' => $message,
            'extracted_count' => $extracted,
            'skipped_protected_count' => $skippedProtected,
            'skipped_data_count' => $skippedProtected,
            'version' => $this->readVersionInfo(),
        ];
    }
}
