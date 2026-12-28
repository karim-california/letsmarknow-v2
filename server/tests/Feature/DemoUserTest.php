<?php

namespace Tests\Feature;

use App\Models\Item;
use App\Models\Organization;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class DemoUserTest extends TestCase
{
    use RefreshDatabase;

    public function test_seeder_creates_demo_user_workspace_and_samples_once(): void
    {
        $this->seed(DatabaseSeeder::class);

        $user = User::where('email', 'demo@riseup-asia.co')->first();
        $this->assertNotNull($user);
        $this->assertSame('Demo User', $user->name);
        $this->assertTrue(Hash::check('LetsMarkNow@123', $user->password));
        $this->assertNotNull($user->email_verified_at);

        $org = Organization::where('owner_id', $user->id)->first();
        $this->assertNotNull($org);
        $this->assertDatabaseHas('spaces', ['organization_id' => $org->id, 'name' => 'Personal']);
        $this->assertDatabaseHas('collections', ['organization_id' => $org->id, 'name' => 'Quick Saves']);
        $this->assertSame(3, Item::where('organization_id', $org->id)->count());

        // Second run: no duplicate user/org/items.
        $this->seed(DatabaseSeeder::class);
        $this->assertSame(1, User::where('email', 'demo@riseup-asia.co')->count());
        $this->assertSame(1, Organization::where('owner_id', $user->id)->count());
        $this->assertSame(3, Item::where('organization_id', $org->id)->count());
    }

    public function test_seeder_never_resets_changed_demo_password(): void
    {
        $this->seed(DatabaseSeeder::class);
        $user = User::where('email', 'demo@riseup-asia.co')->first();
        $user->update(['password' => 'ChangedByAlice@456']);

        $this->seed(DatabaseSeeder::class);

        $this->assertTrue(Hash::check('ChangedByAlice@456', $user->fresh()->password));
        $this->assertFalse(Hash::check('LetsMarkNow@123', $user->fresh()->password));
    }

    public function test_demo_user_can_log_in_via_api(): void
    {
        $this->seed(DatabaseSeeder::class);

        // The SPA login page posts to the API; there is no POST /login.
        $this->get('/login')->assertRedirect('/web/login');
        $this->postJson('/api/v1/auth/signin', [
            'email' => 'demo@riseup-asia.co',
            'password' => 'LetsMarkNow@123',
        ])->assertOk()
            ->assertJsonPath('data.user.email', 'demo@riseup-asia.co')
            ->assertJsonStructure(['data' => ['access_token']]);
    }

    public function test_login_page_prefilled_when_demo_enabled(): void
    {
        $this->createWebAppFixture();
        config(['demo.enabled' => true]);

        $response = $this->get('/web/login')
            ->assertOk()
            ->assertHeader('Content-Type', 'text/html; charset=UTF-8')
            ->assertSee(self::WEBAPP_FIXTURE_MARKER)
            ->assertSee('window.__LMN_DEMO__={"email":"demo@riseup-asia.co","password":"LetsMarkNow@123"};', false);

        // Injected before </head> so the SPA can prefill on boot.
        $content = $response->getContent();
        $this->assertLessThan(strpos($content, '</head>'), strpos($content, 'window.__LMN_DEMO__='));
    }

    public function test_no_prefill_and_no_seeding_when_demo_disabled(): void
    {
        $this->createWebAppFixture();
        config(['demo.enabled' => false]);

        $this->get('/web/login')
            ->assertOk()
            ->assertSee(self::WEBAPP_FIXTURE_MARKER)
            ->assertDontSee('__LMN_DEMO__')
            ->assertDontSee('LetsMarkNow@123');

        $this->seed(DatabaseSeeder::class);
        $this->assertDatabaseMissing('users', ['email' => 'demo@riseup-asia.co']);
        // Plans/flags seeding still runs.
        $this->assertDatabaseHas('plans', ['key' => 'free']);
    }
}
