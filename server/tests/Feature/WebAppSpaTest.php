<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Laravel serves the old web UI SPA under /web/*; the former Inertia
 * top-level paths redirect there and POST web endpoints are gone (the
 * SPA uses /api/v1).
 */
class WebAppSpaTest extends TestCase
{
    use RefreshDatabase;

    public function test_root_and_legacy_paths_redirect_to_web_spa(): void
    {
        $this->get('/')->assertRedirect('/web');

        foreach (['login', 'signup', 'app', 'account', 'billing', 'team', 'settings', 'import-export', 'help', 'download'] as $path) {
            $this->get('/'.$path)->assertRedirect('/web/'.$path);
        }

        $this->get('/share/my-list')->assertRedirect('/web/share/my-list');
        $this->get('/invite/some-token')->assertRedirect('/web/invite/some-token');

        // Query strings survive the redirect.
        $this->get('/app?spaceId=abc')->assertRedirect('/web/app?spaceId=abc');
    }

    public function test_web_and_fallback_serve_spa_index(): void
    {
        $this->createWebAppFixture();
        config(['demo.enabled' => false]);

        foreach (['/web', '/web/login', '/web/app', '/web/share/my-list', '/web/some/deep/route'] as $path) {
            $this->get($path)
                ->assertOk()
                ->assertHeader('Content-Type', 'text/html; charset=UTF-8')
                ->assertSee(self::WEBAPP_FIXTURE_MARKER)
                ->assertDontSee('__LMN_DEMO__');
        }
    }

    public function test_missing_spa_build_returns_plain_503(): void
    {
        config(['webapp.index_path' => sys_get_temp_dir().'/lmn-webapp-missing-'.uniqid().'/index.html']);

        $this->get('/web/login')
            ->assertStatus(503)
            ->assertHeader('Content-Type', 'text/plain; charset=UTF-8')
            ->assertSee('web UI is not built')
            ->assertSee('deploy build');
    }

    public function test_demo_injection_is_json_escaped(): void
    {
        $this->createWebAppFixture();
        config([
            'demo.enabled' => true,
            'demo.email' => 'demo@example.com',
            'demo.password' => '</script><script>alert(1)</script>',
        ]);

        $response = $this->get('/web/login')->assertOk();

        // Injected before </head>, with no literal script breakout.
        $content = $response->getContent();
        $this->assertStringContainsString('window.__LMN_DEMO__=', $content);
        $this->assertLessThan(strpos($content, '</head>'), strpos($content, 'window.__LMN_DEMO__='));
        $this->assertStringNotContainsString('</script><script>alert(1)', $content);
        $this->assertStringContainsString('\\u003C\\/script\\u003E', $content);
    }

    public function test_post_web_endpoints_are_gone_and_api_health_unchanged(): void
    {
        $this->post('/login', ['email' => 'a@example.com', 'password' => 'secret-password'])
            ->assertStatus(405);
        $this->post('/signup', [])->assertStatus(405);
        $this->post('/app/items', [])->assertNotFound();
        $this->post('/share/my-list/unlock', ['password' => 'x'])->assertNotFound();
        $this->post('/logout')->assertNotFound();

        $this->getJson('/api/v1/health')->assertOk()->assertJsonPath('status', 'ok');
        $this->get('/up')->assertOk();
    }
}
