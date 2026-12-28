<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Tests\TestCase;
use ZipArchive;

class SelfUpdateTest extends TestCase
{
    use RefreshDatabase;

    private string $root;

    private string $token = 'test-deploy-token-0123456789abcdef';

    protected function setUp(): void
    {
        parent::setUp();

        $this->root = sys_get_temp_dir().'/lmn-selfupdate-'.uniqid();
        File::ensureDirectoryExists($this->root.'/storage/app');
        File::ensureDirectoryExists($this->root.'/database');
        File::ensureDirectoryExists($this->root.'/public');

        File::put($this->root.'/.env', "APP_KEY=keep-me\n");
        File::put($this->root.'/storage/keep.txt', 'keep-storage');
        File::put($this->root.'/database/database.sqlite', 'keep-db');
        File::put($this->root.'/version.json', json_encode(['version' => '0.0.1']));
        File::put($this->root.'/storage/app/deploy-auth.json', json_encode([
            'token_sha256' => hash('sha256', $this->token),
            'created_at' => '2026-12-28T00:00:00+00:00',
        ]));

        config([
            'deploy.root' => $this->root,
            'deploy.auth_file' => null,
            'deploy.run_migrations' => false,
        ]);
    }

    protected function tearDown(): void
    {
        Artisan::call('up');
        File::deleteDirectory($this->root);
        parent::tearDown();
    }

    /** @param array<string, string> $entries name => contents */
    private function makeZip(array $entries): UploadedFile
    {
        $path = $this->root.'-upload-'.uniqid().'.zip';
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        foreach ($entries as $name => $contents) {
            $zip->addFromString($name, $contents);
        }
        $zip->close();

        return new UploadedFile($path, 'package.zip', 'application/zip', null, true);
    }

    /** @param array<string, string> $extra */
    private function validEntries(array $extra = []): array
    {
        return array_merge([
            'artisan' => "#!/usr/bin/env php\n",
            'public/index.php' => "<?php // front controller\n",
            'vendor/autoload.php' => "<?php // autoload\n",
            'version.json' => json_encode(['version' => '9.9.9']),
            'app/NewFeature.php' => "<?php // new\n",
        ], $extra);
    }

    private function postZip(UploadedFile $file, ?string $token = null)
    {
        $headers = $token === null ? [] : ['HTTP_AUTHORIZATION' => 'Bearer '.$token];

        return $this->call('POST', '/api/v1/system/self-update', [], [], ['package' => $file], $headers);
    }

    public function test_status_and_update_require_valid_token(): void
    {
        $this->getJson('/api/v1/system/self-update')
            ->assertUnauthorized()
            ->assertJsonPath('status', 'unauthorized')
            ->assertJsonPath('is_success', false);

        $this->withToken('wrong-token-that-is-long-enough')
            ->getJson('/api/v1/system/self-update')
            ->assertUnauthorized();

        $this->postZip($this->makeZip($this->validEntries()))
            ->assertUnauthorized();

        $this->postZip($this->makeZip($this->validEntries()), 'wrong-token-that-is-long-enough')
            ->assertUnauthorized();

        $this->assertFileDoesNotExist($this->root.'/app/NewFeature.php');
    }

    public function test_status_ok_with_bearer_and_deploy_token_header(): void
    {
        $this->withToken($this->token)
            ->getJson('/api/v1/system/self-update')
            ->assertOk()
            ->assertJsonPath('is_success', true)
            ->assertJsonPath('is_zip_supported', true)
            ->assertJsonPath('version.version', '0.0.1');

        $this->withHeaders(['X-Deploy-Token' => $this->token])
            ->getJson('/api/v1/system/self-update')
            ->assertOk()
            ->assertJsonPath('is_success', true);
    }

    public function test_update_extracts_and_preserves_env_storage_and_auth(): void
    {
        config(['deploy.run_migrations' => true]);

        $response = $this->postZip($this->makeZip($this->validEntries([
            '.env' => "APP_KEY=attacker\n",
            'storage/keep.txt' => 'overwritten',
            'storage/app/deploy-auth.json' => '{"token_sha256":"'.str_repeat('0', 64).'"}',
            'database/database.sqlite' => 'overwritten-db',
        ])), $this->token);

        $response->assertOk()
            ->assertJsonPath('is_success', true)
            ->assertJsonPath('version.version', '9.9.9')
            ->assertJsonPath('migrate.is_success', true);
        $this->assertGreaterThanOrEqual(5, $response->json('extracted_count'));
        $this->assertSame(4, $response->json('skipped_protected_count'));

        $this->assertFileExists($this->root.'/app/NewFeature.php');
        $this->assertSame("APP_KEY=keep-me\n", File::get($this->root.'/.env'));
        $this->assertSame('keep-storage', File::get($this->root.'/storage/keep.txt'));
        $this->assertSame('keep-db', File::get($this->root.'/database/database.sqlite'));
        $auth = json_decode(File::get($this->root.'/storage/app/deploy-auth.json'), true);
        $this->assertSame(hash('sha256', $this->token), $auth['token_sha256']);

        // Token still works after the update, and the app is not left down.
        $this->withToken($this->token)->getJson('/api/v1/system/self-update')
            ->assertOk()->assertJsonPath('version.version', '9.9.9');
    }

    public function test_unsafe_path_rejected_extracting_nothing(): void
    {
        $response = $this->postZip($this->makeZip($this->validEntries([
            '../evil.php' => "<?php // evil\n",
        ])), $this->token);

        $response->assertStatus(422)->assertJsonPath('is_success', false);
        $this->assertFileDoesNotExist($this->root.'/app/NewFeature.php');
        $this->assertFileDoesNotExist(dirname($this->root).'/evil.php');
    }

    public function test_missing_markers_rejected_extracting_nothing(): void
    {
        $response = $this->postZip($this->makeZip([
            'app/NewFeature.php' => "<?php // new\n",
            'version.json' => json_encode(['version' => '9.9.9']),
        ]), $this->token);

        $response->assertStatus(422)
            ->assertJsonPath('is_success', false)
            ->assertJsonPath('extracted_count', 0);
        $this->assertFileDoesNotExist($this->root.'/app/NewFeature.php');
    }
}
