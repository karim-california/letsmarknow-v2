<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class AutoMigrateTest extends TestCase
{
    private string $tempDir;

    private string $dbPath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tempDir = sys_get_temp_dir().'/lmn-auto-migrate-'.uniqid();
        mkdir($this->tempDir, 0775, true);
        $this->dbPath = $this->tempDir.'/fresh.sqlite';
        touch($this->dbPath);

        // Point the app at a brand-new empty database, like a fresh cPanel
        // extract, with session/cache on the database driver to prove the
        // middleware runs before those tables are needed.
        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => $this->dbPath,
            'session.driver' => 'database',
            'cache.default' => 'database',
            'auto-migrate.enabled' => true,
            'auto-migrate.flag_path' => $this->tempDir.'/.auto-migrated.json',
            'auto-migrate.lock_path' => $this->tempDir.'/.auto-migrate.lock',
        ]);
        DB::purge('sqlite');
        DB::reconnect('sqlite');
    }

    protected function tearDown(): void
    {
        DB::disconnect('sqlite');
        foreach (glob($this->tempDir.'/database/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->tempDir.'/database');
        foreach (glob($this->tempDir.'/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->tempDir);

        parent::tearDown();
    }

    public function test_first_request_migrates_fresh_database_and_seeds(): void
    {
        $this->assertFalse(Schema::hasTable('users'));

        $this->get('/api/v1/health')->assertOk();
        $this->get('/')->assertRedirect('/web');

        $this->assertTrue(Schema::hasTable('users'));
        $this->assertTrue(Schema::hasTable('sessions'));
        $this->assertTrue(Schema::hasTable('cache'));
        $this->assertTrue(Schema::hasTable('organizations'));
        $this->assertDatabaseHas('plans', ['key' => 'free']);
        $this->assertFileExists($this->tempDir.'/.auto-migrated.json');
    }

    public function test_flag_prevents_rerun_on_later_requests(): void
    {
        $this->get('/api/v1/health')->assertOk();

        $flagPath = $this->tempDir.'/.auto-migrated.json';
        $flagBefore = file_get_contents($flagPath);

        // If migrations ran again, this dropped table would come back.
        Schema::drop('plans');

        $this->get('/api/v1/health')->assertOk();
        $this->assertFalse(Schema::hasTable('plans'));
        $this->assertSame($flagBefore, file_get_contents($flagPath));
    }

    public function test_missing_sqlite_file_and_directories_are_auto_created(): void
    {
        // Fresh cPanel extract: no database file, not even its folder.
        $nestedPath = $this->tempDir.'/database/database.sqlite';
        config(['database.connections.sqlite.database' => $nestedPath]);
        DB::purge('sqlite');
        $this->assertFileDoesNotExist($nestedPath);

        $this->get('/api/v1/health')->assertOk();
        $this->get('/')->assertRedirect('/web');

        $this->assertFileExists($nestedPath);
        $this->assertTrue(Schema::hasTable('users'));
        $this->assertDatabaseHas('plans', ['key' => 'free']);
    }

    public function test_migration_failure_returns_plain_503_not_silent(): void
    {
        // Break the database connection: the SQLite path is a directory,
        // which auto-create cannot fix.
        config(['database.connections.sqlite.database' => $this->tempDir]);
        DB::purge('sqlite');

        $this->get('/api/v1/health')
            ->assertStatus(503)
            ->assertJsonPath('is_success', false);

        $this->get('/')
            ->assertStatus(503)
            ->assertSee('still setting up its database');
    }
}
