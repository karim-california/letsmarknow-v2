<?php

namespace Tests\Feature;

use App\Models\Collection;
use App\Models\Group;
use App\Models\Item;
use App\Models\Organization;
use App\Models\OrganizationMember;
use App\Models\ShareLink;
use App\Models\Space;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class SharesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // Project pages live in resources/js/Pages (capital P); Inertia's
        // default testing finder looks in js/pages.
        config(['inertia.pages.paths' => [resource_path('js/Pages')]]);
    }

    /** @return array{user: User, org: Organization, space: Space, collection: Collection, group: Group, item: Item, token: string} */
    private function fixture(string $email = 'alice@example.com'): array
    {
        $user = User::create(['name' => 'Alice', 'email' => $email, 'password' => 'secret-password']);
        $org = Organization::create(['owner_id' => $user->id, 'name' => 'Org', 'slug' => 'org-'.$user->id]);
        OrganizationMember::create(['organization_id' => $org->id, 'user_id' => $user->id, 'role' => 'owner']);
        $space = Space::create(['organization_id' => $org->id, 'name' => 'Work', 'slug' => 'work']);
        $collection = Collection::create([
            'organization_id' => $org->id, 'space_id' => $space->id, 'name' => 'Reading', 'slug' => 'reading',
        ]);
        $group = Group::create([
            'organization_id' => $org->id, 'space_id' => $space->id,
            'collection_id' => $collection->id, 'name' => 'Later',
        ]);
        $item = Item::create([
            'organization_id' => $org->id, 'space_id' => $space->id, 'collection_id' => $collection->id,
            'group_id' => $group->id, 'title' => 'Article', 'url' => 'https://example.com/article',
            'domain' => 'example.com',
        ]);

        return [
            'user' => $user, 'org' => $org, 'space' => $space, 'collection' => $collection,
            'group' => $group, 'item' => $item,
            'token' => $user->createToken('test')->plainTextToken,
        ];
    }

    private function createShare(array $f, array $overrides = []): array
    {
        return $this->withToken($f['token'])->postJson('/api/v1/shares', array_merge([
            'target_type' => 'collection',
            'target_id' => $f['collection']->id,
        ], $overrides))->assertCreated()->json('data');
    }

    public function test_create_share_and_public_metadata_and_contents(): void
    {
        $f = $this->fixture();
        $share = $this->createShare($f, ['slug' => 'reading-list', 'title' => 'My Reading']);

        $this->assertSame('reading-list', $share['slug']);
        $this->assertFalse($share['has_password']);
        $this->assertArrayNotHasKey('password_hash', $share);

        $this->getJson('/api/v1/public/shares/reading-list')
            ->assertOk()
            ->assertJsonPath('data.title', 'My Reading')
            ->assertJsonPath('data.target_type', 'collection')
            ->assertJsonPath('data.has_password', false)
            ->assertJsonPath('data.allow_copy', true)
            ->assertJsonMissingPath('data.password_hash')
            ->assertJsonMissingPath('data.contents');

        $this->getJson('/api/v1/public/shares/reading-list/contents')
            ->assertOk()
            ->assertJsonPath('data.contents.target.name', 'Reading')
            ->assertJsonPath('data.contents.collections.0.groups.0.items.0.title', 'Article')
            ->assertJsonPath('data.contents.items.0.url', 'https://example.com/article')
            ->assertJsonMissingPath('data.share.password_hash');
    }

    public function test_auto_slug_publish_idempotent_and_crud(): void
    {
        $f = $this->fixture();

        $published = $this->withToken($f['token'])->postJson('/api/v1/shares/publish', [
            'target_type' => 'space', 'target_id' => $f['space']->id,
        ])->assertCreated()->json('data');
        $this->assertNotEmpty($published['slug']);
        $this->assertStringStartsWith('work-', $published['slug']);

        // Re-publish returns the same active share, no duplicate.
        $again = $this->withToken($f['token'])->postJson('/api/v1/shares/publish', [
            'target_type' => 'space', 'target_id' => $f['space']->id,
        ])->assertOk()->json('data');
        $this->assertSame($published['id'], $again['id']);
        $this->assertSame(1, ShareLink::count());

        // Space contents nest collections > groups > items.
        $this->getJson("/api/v1/public/shares/{$published['slug']}/contents")
            ->assertOk()
            ->assertJsonPath('data.contents.spaces.0.collections.0.groups.0.items.0.title', 'Article');

        $this->withToken($f['token'])->getJson('/api/v1/shares')
            ->assertOk()->assertJsonCount(1, 'data');
        $this->withToken($f['token'])->getJson("/api/v1/shares/{$published['id']}")
            ->assertOk()->assertJsonPath('data.id', $published['id']);
        $this->withToken($f['token'])->patchJson("/api/v1/shares/{$published['id']}", [
            'title' => 'Renamed', 'allow_copy' => false,
        ])->assertOk()
            ->assertJsonPath('data.title', 'Renamed')
            ->assertJsonPath('data.allow_copy', false);

        // Unauthenticated CRUD is rejected.
        app('auth')->forgetGuards();
        $this->flushHeaders();
        $this->getJson('/api/v1/shares')->assertUnauthorized();
    }

    public function test_password_gating_wrong_and_right(): void
    {
        $f = $this->fixture();
        $this->createShare($f, ['slug' => 'secret-list', 'password' => 'open-sesame']);

        $stored = ShareLink::where('slug', 'secret-list')->firstOrFail();
        $this->assertNotSame('open-sesame', $stored->password_hash);
        $this->assertTrue(Hash::check('open-sesame', $stored->password_hash));

        $this->getJson('/api/v1/public/shares/secret-list')
            ->assertOk()->assertJsonPath('data.has_password', true);
        $this->getJson('/api/v1/public/shares/secret-list/contents')
            ->assertForbidden()->assertJsonPath('needs_password', true);
        $this->postJson('/api/v1/public/shares/secret-list/unlock', ['password' => 'wrong'])
            ->assertForbidden();
        $this->getJson('/api/v1/public/shares/secret-list/contents?password=wrong')
            ->assertForbidden();

        // Correct password via query param.
        $this->getJson('/api/v1/public/shares/secret-list/contents?password=open-sesame')
            ->assertOk()->assertJsonPath('data.contents.items.0.title', 'Article');

        // Correct password via unlock returns contents and sets session flag.
        $this->postJson('/api/v1/public/shares/secret-list/unlock', ['password' => 'open-sesame'])
            ->assertOk()->assertJsonPath('data.contents.items.0.title', 'Article');
        $this->getJson('/api/v1/public/shares/secret-list/contents')
            ->assertOk()->assertJsonPath('data.contents.items.0.title', 'Article');
    }

    public function test_expired_revoked_and_private_shares_are_404(): void
    {
        $f = $this->fixture();

        $expired = $this->createShare($f, ['slug' => 'will-expire', 'expires_at' => now()->addHour()->toIso8601String()]);
        ShareLink::where('id', $expired['id'])->update(['expires_at' => now()->subMinute()]);
        $this->getJson('/api/v1/public/shares/will-expire')->assertNotFound();
        $this->getJson('/api/v1/public/shares/will-expire/contents')->assertNotFound();
        $this->get('/share/will-expire')->assertNotFound();

        $revoked = $this->createShare($f, ['slug' => 'will-revoke']);
        $this->withToken($f['token'])->postJson("/api/v1/shares/{$revoked['id']}/revoke")
            ->assertOk()->assertJsonPath('data.revoked', true);
        $this->getJson('/api/v1/public/shares/will-revoke')->assertNotFound();
        $this->get('/share/will-revoke')->assertNotFound();

        // Destroy also revokes (row kept for counters).
        $destroyed = $this->createShare($f, ['slug' => 'will-destroy']);
        $this->withToken($f['token'])->deleteJson("/api/v1/shares/{$destroyed['id']}")
            ->assertOk()->assertJsonPath('data.revoked', true);
        $this->assertDatabaseHas('share_links', ['id' => $destroyed['id']]);
        $this->getJson('/api/v1/public/shares/will-destroy')->assertNotFound();

        $this->createShare($f, ['slug' => 'private-one', 'visibility' => 'private']);
        $this->getJson('/api/v1/public/shares/private-one')->assertNotFound();
        $this->getJson('/api/v1/public/shares/does-not-exist')->assertNotFound();
    }

    public function test_reserved_invalid_duplicate_slug_and_past_expiry_are_422(): void
    {
        $f = $this->fixture();
        foreach (['admin', 'api', 'app', 'login', 'signup', 'share', 'invite', 'billing',
            'account', 'team', 'settings', 'import-export', 'health', 'up'] as $reserved) {
            $this->withToken($f['token'])->postJson('/api/v1/shares', [
                'target_type' => 'collection', 'target_id' => $f['collection']->id, 'slug' => $reserved,
            ])->assertUnprocessable()->assertJsonValidationErrors('slug');
        }

        $this->withToken($f['token'])->postJson('/api/v1/shares', [
            'target_type' => 'collection', 'target_id' => $f['collection']->id, 'slug' => 'Bad Slug!',
        ])->assertUnprocessable()->assertJsonValidationErrors('slug');

        $this->createShare($f, ['slug' => 'taken-slug']);
        $this->withToken($f['token'])->postJson('/api/v1/shares', [
            'target_type' => 'group', 'target_id' => $f['group']->id, 'slug' => 'taken-slug',
        ])->assertUnprocessable()->assertJsonValidationErrors('slug');

        $this->withToken($f['token'])->postJson('/api/v1/shares', [
            'target_type' => 'collection', 'target_id' => $f['collection']->id,
            'expires_at' => now()->subHour()->toIso8601String(),
        ])->assertUnprocessable()->assertJsonValidationErrors('expires_at');
    }

    public function test_cross_org_target_and_share_access_denied(): void
    {
        $a = $this->fixture('alice@example.com');
        $b = $this->fixture('bob@example.com');
        $shareA = $this->createShare($a, ['slug' => 'alice-list']);

        app('auth')->forgetGuards();
        // Bob cannot share Alice's collection, nor read/update/revoke her share.
        $this->withToken($b['token'])->postJson('/api/v1/shares', [
            'target_type' => 'collection', 'target_id' => $a['collection']->id,
        ])->assertNotFound();
        $this->withToken($b['token'])->postJson('/api/v1/shares/publish', [
            'target_type' => 'space', 'target_id' => $a['space']->id,
        ])->assertNotFound();
        $this->withToken($b['token'])->getJson("/api/v1/shares/{$shareA['id']}")->assertNotFound();
        $this->withToken($b['token'])->patchJson("/api/v1/shares/{$shareA['id']}", ['title' => 'Hacked'])
            ->assertNotFound();
        $this->withToken($b['token'])->postJson("/api/v1/shares/{$shareA['id']}/revoke")->assertNotFound();
        $this->withToken($b['token'])->getJson('/api/v1/shares')->assertOk()->assertJsonCount(0, 'data');

        // Contents contain only the share org's items, even if another org
        // has items pointing at lookalike hierarchy ids is impossible; assert
        // Bob's item never leaks into Alice's share.
        $this->getJson('/api/v1/public/shares/alice-list/contents')
            ->assertOk()->assertJsonCount(1, 'data.contents.items')
            ->assertJsonPath('data.contents.items.0.id', $a['item']->id);
    }

    public function test_view_and_click_counters(): void
    {
        $f = $this->fixture();
        $other = Item::create([
            'organization_id' => $f['org']->id, 'space_id' => $f['space']->id,
            'title' => 'Outside', 'url' => 'https://example.com/outside',
        ]);
        $this->createShare($f, ['slug' => 'counted']);

        // Metadata does not count as a view.
        $this->getJson('/api/v1/public/shares/counted')->assertOk();
        $this->getJson('/api/v1/public/shares/counted')->assertOk();
        $this->assertSame(0, ShareLink::where('slug', 'counted')->value('view_count'));

        $this->getJson('/api/v1/public/shares/counted/contents')->assertOk();
        $this->getJson('/api/v1/public/shares/counted/contents')->assertOk();
        $this->assertSame(2, ShareLink::where('slug', 'counted')->value('view_count'));

        // Click on an item inside the target counts; outside item does not.
        $this->postJson('/api/v1/public/shares/counted/click', ['item_id' => $f['item']->id])
            ->assertOk()->assertJsonPath('data.click_count', 1);
        $this->postJson('/api/v1/public/shares/counted/click', ['item_id' => $other->id])
            ->assertNotFound();
        $this->assertSame(1, ShareLink::where('slug', 'counted')->value('click_count'));
    }

    public function test_rotate_slug_old_slug_404_new_slug_works(): void
    {
        $f = $this->fixture();
        $share = $this->createShare($f, ['slug' => 'old-slug']);

        $rotated = $this->withToken($f['token'])
            ->postJson("/api/v1/shares/{$share['id']}/rotate-slug")
            ->assertOk()->json('data');
        $this->assertNotSame('old-slug', $rotated['slug']);

        $this->getJson('/api/v1/public/shares/old-slug')->assertNotFound();
        $this->getJson("/api/v1/public/shares/{$rotated['slug']}")->assertOk();
        $this->getJson("/api/v1/public/shares/{$rotated['slug']}/contents")
            ->assertOk()->assertJsonPath('data.contents.items.0.title', 'Article');

        // Explicit slug rotation honours reserved-slug validation.
        $this->withToken($f['token'])
            ->postJson("/api/v1/shares/{$share['id']}/rotate-slug", ['slug' => 'admin'])
            ->assertUnprocessable()->assertJsonValidationErrors('slug');
    }

    public function test_web_share_page_and_unlock_flow(): void
    {
        $f = $this->fixture();
        $this->createShare($f, ['slug' => 'web-list', 'password' => 'web-secret', 'title' => 'Web List']);

        $this->get('/share/web-list')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Share/View')
                ->where('share.slug', 'web-list')
                ->where('needs_password', true)
                ->where('contents', null));

        $this->post('/share/web-list/unlock', ['password' => 'wrong'])
            ->assertRedirect()->assertSessionHas('share_error');
        $this->get('/share/web-list')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('needs_password', true));

        $this->post('/share/web-list/unlock', ['password' => 'web-secret'])
            ->assertRedirect('/share/web-list');
        $this->get('/share/web-list')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Share/View')
                ->where('needs_password', false)
                ->where('contents.items.0.title', 'Article'));

        // Public (no password) page shows contents immediately.
        $this->createShare($f, ['slug' => 'web-open', 'target_type' => 'group', 'target_id' => $f['group']->id]);
        $this->get('/share/web-open')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('needs_password', false)
                ->where('contents.groups.0.items.0.title', 'Article'));
    }
}
