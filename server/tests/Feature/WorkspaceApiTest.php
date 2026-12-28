<?php

namespace Tests\Feature;

use App\Models\Collection;
use App\Models\HistoryEvent;
use App\Models\Item;
use App\Models\Space;
use App\Models\Tag;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class WorkspaceApiTest extends TestCase
{
    use RefreshDatabase;

    /** Sign up and return [token, org, space, collection] for the provisioned workspace. */
    private function workspace(string $email = 'alice@example.com'): array
    {
        $token = $this->postJson('/api/v1/auth/signup', [
            'name' => 'Alice Example',
            'email' => $email,
            'password' => 'secret-password',
            'password_confirmation' => 'secret-password',
        ])->assertCreated()->json('data.access_token');

        $user = User::where('email', $email)->firstOrFail();
        $org = $user->organizations()->firstOrFail();
        $space = Space::where('organization_id', $org->id)->firstOrFail();
        $collection = Collection::where('organization_id', $org->id)->firstOrFail();

        return [$token, $org, $space, $collection];
    }

    private function createItem(string $token, string $collectionId, array $overrides = []): array
    {
        return $this->withToken($token)->postJson('/api/v1/items', array_merge([
            'collection_id' => $collectionId,
            'title' => 'Example',
            'url' => 'https://example.com/'.Str::random(8),
        ], $overrides))->assertCreated()->json('data');
    }

    public function test_history_recorded_undo_create_and_redo(): void
    {
        [$token, , , $collection] = $this->workspace();
        $item = $this->createItem($token, $collection->id, ['title' => 'Undo Me']);

        $events = $this->withToken($token)
            ->getJson("/api/v1/history?entity_type=item&entity_id={$item['id']}&limit=10")
            ->assertOk()->assertJsonPath('meta.total', 1)->json('data');
        $event = $events[0];
        $this->assertSame('created', $event['action']);
        $this->withToken($token)->getJson("/api/v1/history/{$event['id']}")
            ->assertOk()->assertJsonPath('data.entity.title', 'Undo Me');

        // Redo before undo is rejected.
        $this->withToken($token)->postJson("/api/v1/history/{$event['id']}/redo")->assertUnprocessable();

        $this->withToken($token)->postJson("/api/v1/history/{$event['id']}/undo")
            ->assertOk()->assertJsonPath('data.entity.deleted_at', fn ($v) => $v !== null);
        $this->assertSoftDeleted('items', ['id' => $item['id']]);
        $this->withToken($token)->getJson("/api/v1/items/{$item['id']}")->assertNotFound();
        // Undo itself is not recorded as a new history event.
        $this->assertSame(1, HistoryEvent::where('entity_id', $item['id'])->count());
        $this->assertNotNull(HistoryEvent::findOrFail($event['id'])->undone_at);

        // Double undo is rejected.
        $this->withToken($token)->postJson("/api/v1/history/{$event['id']}/undo")->assertUnprocessable();

        $this->withToken($token)->postJson("/api/v1/history/{$event['id']}/redo")
            ->assertOk()->assertJsonPath('data.undone_at', null);
        $this->assertDatabaseHas('items', ['id' => $item['id'], 'deleted_at' => null]);
        $this->withToken($token)->getJson("/api/v1/items/{$item['id']}")->assertOk();
    }

    public function test_history_undo_and_redo_update(): void
    {
        [$token, , , $collection] = $this->workspace();
        $item = $this->createItem($token, $collection->id, ['title' => 'Original']);
        $this->withToken($token)->patchJson("/api/v1/items/{$item['id']}", ['title' => 'Changed'])
            ->assertOk()->assertJsonPath('data.title', 'Changed');

        $event = HistoryEvent::where('entity_id', $item['id'])
            ->where('action', 'updated')->latest('created_at')->firstOrFail();

        $this->withToken($token)->postJson("/api/v1/history/{$event->id}/undo")->assertOk();
        $this->assertDatabaseHas('items', ['id' => $item['id'], 'title' => 'Original']);

        $this->withToken($token)->postJson("/api/v1/history/{$event->id}/redo")->assertOk();
        $this->assertDatabaseHas('items', ['id' => $item['id'], 'title' => 'Changed']);
    }

    public function test_trash_restore_purge_and_empty_count(): void
    {
        [$token, , , $collection] = $this->workspace();
        $a = $this->createItem($token, $collection->id, ['title' => 'A']);
        $b = $this->createItem($token, $collection->id, ['title' => 'B']);
        $this->withToken($token)->deleteJson("/api/v1/items/{$a['id']}")->assertOk();
        $this->withToken($token)->deleteJson("/api/v1/items/{$b['id']}")->assertOk();

        $trash = $this->withToken($token)->getJson('/api/v1/trash')->assertOk()->json('data');
        $this->assertCount(2, $trash['items']);
        $this->assertCount(0, $trash['collections']);
        $this->assertCount(0, $trash['groups']);
        $this->assertCount(0, $trash['spaces']);

        $this->withToken($token)->postJson("/api/v1/trash/item/{$a['id']}/restore")
            ->assertOk()->assertJsonPath('data.deleted_at', null);
        $this->withToken($token)->getJson("/api/v1/items/{$a['id']}")->assertOk();

        $this->withToken($token)->deleteJson("/api/v1/trash/items/{$b['id']}")->assertOk();
        $this->assertDatabaseMissing('items', ['id' => $b['id']]);

        // Empty purges everything trashed and reports the real count.
        $group = $this->withToken($token)->postJson('/api/v1/groups', [
            'collection_id' => $collection->id, 'name' => 'Later',
        ])->assertCreated()->json('data');
        $this->withToken($token)->deleteJson("/api/v1/items/{$a['id']}")->assertOk();
        $this->withToken($token)->deleteJson("/api/v1/groups/{$group['id']}")->assertOk();

        $this->withToken($token)->postJson('/api/v1/trash/empty')
            ->assertOk()->assertJsonPath('data.purged_count', 2);
        $trash = $this->withToken($token)->getJson('/api/v1/trash')->assertOk()->json('data');
        $this->assertCount(0, $trash['items']);
        $this->assertCount(0, $trash['groups']);
        $this->withToken($token)->postJson('/api/v1/trash/empty')
            ->assertOk()->assertJsonPath('data.purged_count', 0);
    }

    public function test_next_items_crud_reorder_poll_and_clear_completed(): void
    {
        [$token, , , $collection] = $this->workspace();
        $item = $this->createItem($token, $collection->id, ['title' => 'Read This']);

        $one = $this->withToken($token)->postJson('/api/v1/next-items', ['item_id' => $item['id']])
            ->assertCreated()->assertJsonPath('data.title', 'Read This')->json('data');
        $two = $this->withToken($token)->postJson('/api/v1/next-items', [
            'title' => 'Second', 'url' => 'https://example.com/two',
        ])->assertCreated()->json('data');
        $three = $this->withToken($token)->postJson('/api/v1/next-items', ['title' => 'Third'])
            ->assertCreated()->json('data');

        $this->withToken($token)->getJson('/api/v1/next-items')
            ->assertOk()->assertJsonCount(3, 'data')
            ->assertJsonPath('data.0.id', $one['id']);

        $this->withToken($token)->patchJson("/api/v1/next-items/{$two['id']}", ['title' => 'Second v2'])
            ->assertOk()->assertJsonPath('data.title', 'Second v2');

        // Complete via PATCH completed_at, uncomplete with null, complete via endpoint.
        $this->withToken($token)->patchJson("/api/v1/next-items/{$one['id']}", [
            'completed_at' => now()->toIso8601String(),
        ])->assertOk()->assertJsonPath('data.completed_at', fn ($v) => $v !== null);
        $this->withToken($token)->patchJson("/api/v1/next-items/{$one['id']}", ['completed_at' => null])
            ->assertOk()->assertJsonPath('data.completed_at', null);
        $this->withToken($token)->postJson("/api/v1/next-items/{$one['id']}/complete")
            ->assertOk()->assertJsonPath('data.completed_at', fn ($v) => $v !== null);

        $reordered = $this->withToken($token)->postJson('/api/v1/next-items/reorder', [
            'ids' => [$three['id'], $two['id'], $one['id']],
        ])->assertOk()->json('data');
        $this->assertSame([$three['id'], $two['id'], $one['id']], array_column($reordered, 'id'));
        $this->assertSame([0, 1, 2], array_column($reordered, 'position'));

        $since = urlencode(now()->subHour()->toIso8601String());
        $poll = $this->withToken($token)->getJson("/api/v1/next-items/poll?updated_since={$since}")
            ->assertOk()->json('data');
        $this->assertCount(3, $poll['changed']);
        $this->assertNotEmpty($poll['server_time']);

        $future = urlencode(now()->addHour()->toIso8601String());
        $this->withToken($token)->getJson("/api/v1/next-items/poll?updated_since={$future}")
            ->assertOk()->assertJsonCount(0, 'data.changed');

        $this->withToken($token)->postJson('/api/v1/next-items/clear-completed')
            ->assertOk()->assertJsonPath('data.cleared_count', 1);
        $this->withToken($token)->getJson('/api/v1/next-items')->assertOk()->assertJsonCount(2, 'data');

        $this->withToken($token)->deleteJson("/api/v1/next-items/{$three['id']}")->assertOk();
        $this->withToken($token)->getJson("/api/v1/next-items/{$three['id']}")->assertNotFound();
    }

    public function test_search_filters(): void
    {
        [$token, , $space, $collection] = $this->workspace();
        $laravel = $this->createItem($token, $collection->id, [
            'title' => 'Laravel Docs', 'url' => 'https://laravel.com/docs',
        ]);
        $this->createItem($token, $collection->id, [
            'title' => 'Vue Guide', 'url' => 'https://vuejs.org/guide',
        ]);
        $this->withToken($token)->patchJson("/api/v1/items/{$laravel['id']}", ['is_starred' => true])->assertOk();
        $this->withToken($token)->postJson("/api/v1/items/{$laravel['id']}/tags", ['name' => 'php'])->assertCreated();

        $reading = $this->withToken($token)->postJson('/api/v1/collections', [
            'space_id' => $space->id, 'name' => 'Reading List',
        ])->assertCreated()->json('data');
        $this->withToken($token)->postJson('/api/v1/groups', [
            'collection_id' => $reading['id'], 'name' => 'Reading Queue',
        ])->assertCreated();

        $search = fn (string $q) => $this->withToken($token)
            ->getJson('/api/v1/search?q='.urlencode($q))->assertOk()->json('data');

        $this->assertCount(1, $search('laravel')['items']);
        $this->assertSame($laravel['id'], $search('tag:php')['items'][0]['id']);
        $this->assertCount(1, $search('domain:laravel.com')['items']);
        $this->assertCount(1, $search('is:starred')['items']);
        $this->assertCount(2, $search('space:Personal')['items']);
        $this->assertCount(1, $search('docs tag:php domain:laravel.com is:starred')['items']);
        $this->assertCount(0, $search('docs tag:python')['items']);

        $byName = $search('Reading');
        $this->assertCount(1, $byName['collections']);
        $this->assertCount(1, $byName['groups']);
        $this->assertCount(0, $byName['items']);
    }

    public function test_bulk_items_transactional_rollback_and_success(): void
    {
        [$token, , $space, $collection] = $this->workspace();
        $existing = $this->createItem($token, $collection->id, ['title' => 'Existing']);

        // A bad operation rolls back the whole batch.
        $this->withToken($token)->postJson('/api/v1/bulk/items', [
            'operations' => [
                ['action' => 'create', 'collection_id' => $collection->id,
                    'title' => 'Should Roll Back', 'url' => 'https://example.com/rollback'],
                ['action' => 'star', 'item_id' => $existing['id']],
                ['action' => 'delete', 'item_id' => (string) Str::uuid()],
            ],
        ])->assertUnprocessable();
        $this->assertDatabaseMissing('items', ['title' => 'Should Roll Back']);
        $this->assertDatabaseHas('items', ['id' => $existing['id'], 'is_starred' => false]);

        $target = $this->withToken($token)->postJson('/api/v1/collections', [
            'space_id' => $space->id, 'name' => 'Target',
        ])->assertCreated()->json('data');

        $results = $this->withToken($token)->postJson('/api/v1/bulk/items', [
            'operations' => [
                ['action' => 'create', 'collection_id' => $target['id'],
                    'title' => 'Bulk Created', 'url' => 'https://example.com/bulk'],
                ['action' => 'move', 'item_id' => $existing['id'], 'collection_id' => $target['id']],
                ['action' => 'tag', 'item_id' => $existing['id'], 'name' => 'bulk-tag'],
                ['action' => 'star', 'item_id' => $existing['id']],
            ],
        ])->assertOk()->json('data.results');
        $this->assertCount(4, $results);
        $this->assertDatabaseHas('items', ['title' => 'Bulk Created', 'collection_id' => $target['id']]);
        $this->assertDatabaseHas('items', [
            'id' => $existing['id'], 'collection_id' => $target['id'], 'is_starred' => true,
        ]);
        $this->assertSame(1, Tag::where('name', 'bulk-tag')->firstOrFail()->usage_count);

        $this->withToken($token)->postJson('/api/v1/bulk/items', [
            'operations' => [['action' => 'unstar', 'item_id' => $existing['id']]],
        ])->assertOk();
        $this->assertDatabaseHas('items', ['id' => $existing['id'], 'is_starred' => false]);
    }

    public function test_session_save_dedupe_and_preview(): void
    {
        [$token, , , $collection] = $this->workspace();
        $this->createItem($token, $collection->id, [
            'title' => 'Already Saved', 'url' => 'https://example.com/a',
        ]);
        $tabs = [
            ['title' => 'A again', 'url' => 'https://example.com/a'],
            ['title' => 'B', 'url' => 'https://example.com/b', 'favicon_url' => 'https://example.com/f.ico'],
            ['title' => 'B again', 'url' => 'https://example.com/b'],
            ['title' => 'Extensions', 'url' => 'chrome://extensions'],
            ['title' => 'Blank', 'url' => 'about:blank'],
            ['title' => 'Extension page', 'url' => 'chrome-extension://abc/page.html'],
            ['title' => 'C', 'url' => 'https://example.com/c'],
        ];
        $payload = ['collection_id' => $collection->id, 'tabs' => $tabs, 'dedupe' => true];

        $before = Item::count();
        $this->withToken($token)->postJson('/api/v1/sessions/save/preview', $payload)
            ->assertOk()
            ->assertJsonPath('data.would_create', 2)
            ->assertJsonPath('data.skipped', 5);
        $this->assertSame($before, Item::count());

        $this->withToken($token)->postJson('/api/v1/sessions/save', $payload)
            ->assertCreated()
            ->assertJsonPath('data.created_count', 2)
            ->assertJsonPath('data.skipped_count', 5);
        $this->assertDatabaseHas('items', ['url' => 'https://example.com/b', 'source' => 'session']);
        $this->assertDatabaseHas('items', ['url' => 'https://example.com/c']);
        $this->assertDatabaseMissing('items', ['url' => 'chrome://extensions']);

        // Saving the same session again creates nothing new.
        $this->withToken($token)->postJson('/api/v1/sessions/save', $payload)
            ->assertCreated()->assertJsonPath('data.created_count', 0);
    }

    public function test_tags_crud_attach_and_detach(): void
    {
        [$token, , , $collection] = $this->workspace();
        $item = $this->createItem($token, $collection->id);

        $tag = $this->withToken($token)->postJson('/api/v1/tags', ['name' => 'Reading'])
            ->assertCreated()->assertJsonPath('data.usage_count', 0)->json('data');
        $this->withToken($token)->postJson('/api/v1/tags', ['name' => 'reading'])->assertUnprocessable();
        $this->withToken($token)->getJson('/api/v1/tags')->assertOk()->assertJsonCount(1, 'data');
        $this->withToken($token)->getJson("/api/v1/tags/{$tag['id']}")->assertOk();

        $this->withToken($token)->postJson("/api/v1/items/{$item['id']}/tags", ['tag_id' => $tag['id']])
            ->assertCreated()->assertJsonPath('data.usage_count', 1);
        // Attaching again does not double-count.
        $this->withToken($token)->postJson("/api/v1/items/{$item['id']}/tags", ['tag_id' => $tag['id']])
            ->assertOk()->assertJsonPath('data.usage_count', 1);

        $byName = $this->withToken($token)->postJson("/api/v1/items/{$item['id']}/tags", ['name' => 'php'])
            ->assertCreated()->assertJsonPath('data.usage_count', 1)->json('data');

        $this->withToken($token)->deleteJson("/api/v1/items/{$item['id']}/tags/{$tag['id']}")
            ->assertOk()->assertJsonPath('data.detached', true)
            ->assertJsonPath('data.tag.usage_count', 0);

        $this->withToken($token)->patchJson("/api/v1/tags/{$byName['id']}", ['name' => 'PHP 8'])
            ->assertOk()->assertJsonPath('data.slug', 'php-8');
        $this->withToken($token)->deleteJson("/api/v1/tags/{$byName['id']}")->assertOk();
        $this->withToken($token)->getJson("/api/v1/tags/{$byName['id']}")->assertNotFound();
    }

    public function test_mindmap_layout_put_and_get(): void
    {
        [$token, $org, , $collection] = $this->workspace();
        $scope = "scope_type=collection&scope_id={$collection->id}";

        $this->withToken($token)->getJson("/api/v1/mindmap-layout?{$scope}")
            ->assertOk()->assertJsonPath('data.layout', null);

        $layout = ['nodes' => [['id' => 'n1', 'x' => 10, 'y' => 20]], 'edges' => []];
        $this->withToken($token)->putJson('/api/v1/mindmap-layout', [
            'scope_type' => 'collection', 'scope_id' => $collection->id, 'layout' => $layout,
        ])->assertOk()->assertJsonPath('data.layout.nodes.0.id', 'n1');

        $this->withToken($token)->getJson("/api/v1/mindmap-layout?{$scope}")
            ->assertOk()->assertJsonPath('data.layout.nodes.0.x', 10);

        // PUT replaces the stored layout.
        $this->withToken($token)->putJson('/api/v1/mindmap-layout', [
            'scope_type' => 'collection', 'scope_id' => $collection->id,
            'layout' => ['nodes' => [], 'edges' => [['from' => 'n1', 'to' => 'n2']]],
        ])->assertOk()->assertJsonPath('data.layout.edges.0.to', 'n2');
        $this->assertDatabaseCount('mindmap_layouts', 1);

        // Organization scope is valid; unknown scope is 404.
        $this->withToken($token)->putJson('/api/v1/mindmap-layout', [
            'scope_type' => 'organization', 'scope_id' => $org->id, 'layout' => ['nodes' => []],
        ])->assertOk();
        $this->withToken($token)->getJson('/api/v1/mindmap-layout?scope_type=collection&scope_id='.Str::uuid())
            ->assertNotFound();
    }

    public function test_cross_org_access_is_404(): void
    {
        [$tokenA, , , $collectionA] = $this->workspace();
        $item = $this->createItem($tokenA, $collectionA->id, ['title' => 'Private Link']);
        $event = HistoryEvent::where('entity_id', $item['id'])->firstOrFail();
        $next = $this->withToken($tokenA)->postJson('/api/v1/next-items', ['title' => 'Private Next'])
            ->assertCreated()->json('data');
        $tag = $this->withToken($tokenA)->postJson('/api/v1/tags', ['name' => 'private'])
            ->assertCreated()->json('data');
        $this->withToken($tokenA)->deleteJson("/api/v1/items/{$item['id']}")->assertOk();

        [$tokenB] = $this->workspace('bob@example.com');
        app('auth')->forgetGuards();

        $this->withToken($tokenB)->getJson("/api/v1/history/{$event->id}")->assertNotFound();
        $this->withToken($tokenB)->postJson("/api/v1/history/{$event->id}/undo")->assertNotFound();
        $this->withToken($tokenB)->postJson("/api/v1/trash/item/{$item['id']}/restore")->assertNotFound();
        $this->withToken($tokenB)->deleteJson("/api/v1/trash/item/{$item['id']}")->assertNotFound();
        $this->withToken($tokenB)->getJson("/api/v1/next-items/{$next['id']}")->assertNotFound();
        $this->withToken($tokenB)->getJson("/api/v1/tags/{$tag['id']}")->assertNotFound();
        $this->withToken($tokenB)->getJson("/api/v1/search?q=Private")
            ->assertOk()->assertJsonCount(0, 'data.items');
        $this->withToken($tokenB)
            ->getJson("/api/v1/mindmap-layout?scope_type=collection&scope_id={$collectionA->id}")
            ->assertNotFound();
    }

    public function test_dashboard_search_filters_items_and_create_still_works(): void
    {
        [$token, , , $collection] = $this->workspace();
        $this->createItem($token, $collection->id, [
            'title' => 'Needle Haystack', 'url' => 'https://example.com/needle',
        ]);
        $this->createItem($token, $collection->id, [
            'title' => 'Other Link', 'url' => 'https://example.com/other',
        ]);
        $this->createWebAppFixture();

        // Legacy dashboard path redirects to the SPA (query preserved);
        // the SPA dashboard searches/creates via the API.
        $this->get('/app?q=needle')->assertRedirect('/web/app?q=needle');
        $this->get('/web/app')->assertOk()->assertSee(self::WEBAPP_FIXTURE_MARKER);

        $search = $this->withToken($token)->getJson('/api/v1/search?q=needle')
            ->assertOk()->json('data');
        $this->assertCount(1, $search['items']);
        $this->assertSame('Needle Haystack', $search['items'][0]['title']);

        $this->withToken($token)->getJson("/api/v1/items?collection_id={$collection->id}")
            ->assertOk()->assertJsonCount(2, 'data');

        // No POST web create; API create still works.
        $this->post('/app/items', [
            'collection_id' => $collection->id,
            'title' => 'Web Created',
            'url' => 'https://example.com/web-created',
        ])->assertNotFound();

        $this->createItem($token, $collection->id, [
            'title' => 'Web Created',
            'url' => 'https://example.com/web-created',
        ]);
        $this->assertDatabaseHas('items', ['title' => 'Web Created']);
    }
}
