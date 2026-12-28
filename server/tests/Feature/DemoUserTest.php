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

    protected function setUp(): void
    {
        parent::setUp();
        // Project pages live in resources/js/Pages (capital P).
        config(['inertia.pages.paths' => [resource_path('js/Pages')]]);
    }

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

    public function test_demo_user_can_log_in_on_web(): void
    {
        $this->seed(DatabaseSeeder::class);

        $this->post('/login', [
            'email' => 'demo@riseup-asia.co',
            'password' => 'LetsMarkNow@123',
        ])->assertRedirect('/app');

        $this->assertAuthenticated();
    }

    public function test_login_page_prefilled_when_demo_enabled(): void
    {
        config(['demo.enabled' => true]);

        $this->get('/login')->assertOk()->assertInertia(fn ($page) => $page
            ->component('Auth/Login')
            ->where('demoLogin.email', 'demo@riseup-asia.co')
            ->where('demoLogin.password', 'LetsMarkNow@123'));
    }

    public function test_no_prefill_and_no_seeding_when_demo_disabled(): void
    {
        config(['demo.enabled' => false]);

        $this->get('/login')->assertOk()->assertInertia(fn ($page) => $page
            ->component('Auth/Login')
            ->where('demoLogin', null));

        $this->seed(DatabaseSeeder::class);
        $this->assertDatabaseMissing('users', ['email' => 'demo@riseup-asia.co']);
        // Plans/flags seeding still runs.
        $this->assertDatabaseHas('plans', ['key' => 'free']);
    }
}
