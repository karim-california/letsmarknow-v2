<?php

namespace Tests\Feature;

use App\Models\Collection;
use App\Models\Organization;
use App\Models\Space;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PhaseOneTest extends TestCase
{
    use RefreshDatabase;

    private function signupPayload(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Alice Example',
            'email' => 'alice@example.com',
            'password' => 'secret-password',
            'password_confirmation' => 'secret-password',
        ], $overrides);
    }

    public function test_api_signup_creates_personal_org_space_and_quick_saves(): void
    {
        $response = $this->postJson('/api/v1/auth/signup', $this->signupPayload());

        $response->assertCreated()
            ->assertJsonPath('data.user.email', 'alice@example.com')
            ->assertJsonStructure(['data' => ['access_token', 'organization']]);

        $user = User::where('email', 'alice@example.com')->firstOrFail();
        $org = $user->organizations()->firstOrFail();
        $this->assertSame('owner', $org->pivot->role);
        $space = Space::where('organization_id', $org->id)->firstOrFail();
        $this->assertDatabaseHas('collections', [
            'organization_id' => $org->id,
            'space_id' => $space->id,
            'name' => 'Quick Saves',
        ]);
    }

    public function test_signin_token_works_and_signout_revokes_it(): void
    {
        $this->postJson('/api/v1/auth/signup', $this->signupPayload())->assertCreated();

        $signin = $this->postJson('/api/v1/auth/signin', [
            'email' => 'alice@example.com',
            'password' => 'secret-password',
        ])->assertOk();
        $token = $signin->json('data.access_token');
        $this->assertNotEmpty($token);

        $this->withToken($token)->getJson('/api/v1/spaces')
            ->assertOk()->assertJsonPath('data.0.name', 'Personal');

        $this->withToken($token)->postJson('/api/v1/auth/signout')->assertOk();
        app('auth')->forgetGuards();
        $this->withToken($token)->getJson('/api/v1/spaces')->assertUnauthorized();
    }

    public function test_signin_rejects_wrong_password(): void
    {
        $this->postJson('/api/v1/auth/signup', $this->signupPayload())->assertCreated();
        $this->postJson('/api/v1/auth/signin', [
            'email' => 'alice@example.com',
            'password' => 'wrong-password',
        ])->assertUnprocessable();
    }

    public function test_unauthenticated_api_requests_are_401_and_health_is_public(): void
    {
        $this->getJson('/api/v1/health')->assertOk()->assertJsonPath('status', 'ok');
        $this->getJson('/api/v1/spaces')->assertUnauthorized();
        $this->getJson('/api/v1/organizations')->assertUnauthorized();
        $this->postJson('/api/v1/items', ['url' => 'https://example.com'])->assertUnauthorized();
    }

    public function test_crud_happy_path_space_collection_group_item(): void
    {
        $token = $this->postJson('/api/v1/auth/signup', $this->signupPayload())
            ->assertCreated()->json('data.access_token');

        $space = $this->withToken($token)->postJson('/api/v1/spaces', ['name' => 'Work'])
            ->assertCreated()->json('data');
        $collection = $this->withToken($token)->postJson('/api/v1/collections', [
            'space_id' => $space['id'], 'name' => 'Reading', 'view_mode' => 'grid',
        ])->assertCreated()->assertJsonPath('data.default_view_mode', 'grid')->json('data');
        $group = $this->withToken($token)->postJson('/api/v1/groups', [
            'collection_id' => $collection['id'], 'name' => 'Later',
        ])->assertCreated()->json('data');
        $item = $this->withToken($token)->postJson('/api/v1/items', [
            'group_id' => $group['id'], 'url' => 'https://example.com/article', 'title' => 'Article',
        ])->assertCreated()
            ->assertJsonPath('data.domain', 'example.com')
            ->assertJsonPath('data.collection_id', $collection['id'])
            ->json('data');

        $this->withToken($token)->patchJson("/api/v1/items/{$item['id']}", ['is_starred' => true])
            ->assertOk()->assertJsonPath('data.is_starred', true);
        $this->withToken($token)->getJson("/api/v1/items?collection_id={$collection['id']}")
            ->assertOk()->assertJsonCount(1, 'data');
        $this->withToken($token)->deleteJson("/api/v1/items/{$item['id']}")->assertOk();
        $this->withToken($token)->getJson("/api/v1/items/{$item['id']}")->assertNotFound();

        $org = $this->withToken($token)->postJson('/api/v1/organizations', ['name' => 'Team Org'])
            ->assertCreated()->json('data');
        $this->withToken($token)->withHeader('X-Organization-Id', $org['id'])
            ->getJson('/api/v1/spaces')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_cross_org_access_is_denied(): void
    {
        $tokenA = $this->postJson('/api/v1/auth/signup', $this->signupPayload())
            ->assertCreated()->json('data.access_token');
        $spaceA = $this->withToken($tokenA)->getJson('/api/v1/spaces')->json('data.0');
        $collectionA = Collection::where('space_id', $spaceA['id'])->firstOrFail();

        $tokenB = $this->postJson('/api/v1/auth/signup', $this->signupPayload([
            'name' => 'Bob Example', 'email' => 'bob@example.com',
        ]))->assertCreated()->json('data.access_token');

        app('auth')->forgetGuards();
        $this->withToken($tokenB)->getJson("/api/v1/spaces/{$spaceA['id']}")->assertNotFound();
        $this->withToken($tokenB)->patchJson("/api/v1/spaces/{$spaceA['id']}", ['name' => 'Hacked'])->assertNotFound();
        $this->withToken($tokenB)->deleteJson("/api/v1/collections/{$collectionA->id}")->assertNotFound();
        $this->withToken($tokenB)->postJson('/api/v1/items', [
            'collection_id' => $collectionA->id, 'url' => 'https://example.com',
        ])->assertNotFound();
        $orgA = Organization::findOrFail($spaceA['organization_id']);
        $this->withToken($tokenB)->withHeader('X-Organization-Id', $orgA->id)
            ->getJson('/api/v1/spaces')->assertNotFound();
    }

    public function test_web_paths_redirect_to_spa_and_auth_flows_use_api(): void
    {
        $this->createWebAppFixture();

        $this->get('/')->assertRedirect('/web');
        $this->get('/app')->assertRedirect('/web/app');
        $this->get('/login')->assertRedirect('/web/login');
        $this->get('/signup')->assertRedirect('/web/signup');
        $this->get('/web/app')->assertOk()->assertSee(self::WEBAPP_FIXTURE_MARKER);

        // POST web endpoints are gone; the SPA uses /api/v1.
        $this->post('/signup', $this->signupPayload())->assertStatus(405);
        $this->post('/login', ['email' => 'alice@example.com', 'password' => 'secret-password'])
            ->assertStatus(405);
        $this->post('/logout')->assertNotFound();

        $token = $this->postJson('/api/v1/auth/signup', $this->signupPayload())
            ->assertCreated()->json('data.access_token');

        $space = Space::firstOrFail();
        $this->withToken($token)->postJson('/api/v1/collections', [
            'space_id' => $space->id, 'name' => 'Web Collection',
        ])->assertCreated();
        $this->assertDatabaseHas('collections', ['name' => 'Web Collection']);

        $this->withToken($token)->postJson('/api/v1/auth/signout')->assertOk();
        app('auth')->forgetGuards();
        $this->withToken($token)->getJson('/api/v1/spaces')->assertUnauthorized();

        $this->postJson('/api/v1/auth/signin', [
            'email' => 'alice@example.com', 'password' => 'secret-password',
        ])->assertOk()->assertJsonStructure(['data' => ['access_token']]);
    }
}
