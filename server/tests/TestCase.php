<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    /** Marker text inside the temp SPA fixture index.html. */
    protected const WEBAPP_FIXTURE_MARKER = 'LMN-SPA-FIXTURE';

    private ?string $webAppFixtureDir = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    protected function tearDown(): void
    {
        if ($this->webAppFixtureDir !== null) {
            @unlink($this->webAppFixtureDir.'/index.html');
            @rmdir($this->webAppFixtureDir);
            $this->webAppFixtureDir = null;
        }

        parent::tearDown();
    }

    /**
     * Point the /web SPA routes at a temp webapp/index.html fixture (via
     * config('webapp.index_path')) so SPA 200 assertions do not depend on
     * a real frontend build in public/webapp/. Cleaned up in tearDown.
     */
    protected function createWebAppFixture(): void
    {
        $this->webAppFixtureDir = sys_get_temp_dir().'/lmn-webapp-'.uniqid();
        mkdir($this->webAppFixtureDir, 0775, true);
        file_put_contents(
            $this->webAppFixtureDir.'/index.html',
            '<!DOCTYPE html><html><head><title>LetsMarkNow</title></head>'
            .'<body><div id="root">'.self::WEBAPP_FIXTURE_MARKER.'</div></body></html>'
        );

        config(['webapp.index_path' => $this->webAppFixtureDir.'/index.html']);
    }
}
