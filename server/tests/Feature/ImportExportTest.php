<?php

namespace Tests\Feature;

use App\Models\Collection;
use App\Models\Group;
use App\Models\Item;
use App\Models\Organization;
use App\Models\Space;
use App\Models\Tag;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class ImportExportTest extends TestCase
{
    use RefreshDatabase;

    private function signup(string $email = 'alice@example.com', string $name = 'Alice Example'): string
    {
        return $this->postJson('/api/v1/auth/signup', [
            'name' => $name,
            'email' => $email,
            'password' => 'secret-password',
            'password_confirmation' => 'secret-password',
        ])->assertCreated()->json('data.access_token');
    }

    private function orgFor(string $email): Organization
    {
        return User::where('email', $email)->firstOrFail()->organizations()->firstOrFail();
    }

    /** Seed Work space > Reading collection > Later group > tagged item, plus one ungrouped item. */
    private function seedWorkspace(Organization $org): void
    {
        $space = Space::create([
            'organization_id' => $org->id, 'name' => 'Work', 'slug' => 'work', 'position' => 1,
        ]);
        $collection = Collection::create([
            'organization_id' => $org->id, 'space_id' => $space->id,
            'name' => 'Reading', 'slug' => 'reading', 'position' => 0,
        ]);
        $group = Group::create([
            'organization_id' => $org->id, 'space_id' => $space->id,
            'collection_id' => $collection->id, 'name' => 'Later', 'position' => 0,
        ]);
        $grouped = Item::create([
            'organization_id' => $org->id, 'space_id' => $space->id,
            'collection_id' => $collection->id, 'group_id' => $group->id,
            'title' => 'Grouped Article', 'url' => 'https://example.com/grouped',
            'domain' => 'example.com', 'description' => 'Read this later', 'is_starred' => true,
        ]);
        $tag = Tag::create([
            'organization_id' => $org->id, 'name' => 'research', 'slug' => 'research',
        ]);
        $grouped->tags()->attach($tag->id);
        Item::create([
            'organization_id' => $org->id, 'space_id' => $space->id,
            'collection_id' => $collection->id, 'group_id' => null,
            'title' => 'Ungrouped Article', 'url' => 'https://example.com/ungrouped',
            'domain' => 'example.com',
        ]);
    }

    public function test_export_json_then_import_into_new_org_roundtrip(): void
    {
        $tokenA = $this->signup();
        $this->seedWorkspace($this->orgFor('alice@example.com'));

        $export = $this->withToken($tokenA)->get('/api/v1/export?format=json');
        $export->assertOk()
            ->assertHeader('Content-Type', 'application/json')
            ->assertDownload();
        $content = $export->getContent();
        $decoded = json_decode($content, true);
        $this->assertSame('letsmarknow', $decoded['format']);
        // Personal (Quick Saves) + Work (Reading > Later).
        $this->assertCount(2, $decoded['spaces']);

        $tokenB = $this->signup('bob@example.com', 'Bob Example');
        $orgB = $this->orgFor('bob@example.com');
        app('auth')->forgetGuards();

        $commit = $this->withToken($tokenB)->postJson('/api/v1/import/commit', [
            'format' => 'json',
            'content' => $content,
        ]);
        $commit->assertOk()
            ->assertJsonPath('data.created.spaces', 1)        // new "Imported" space
            ->assertJsonPath('data.created.collections', 2)   // Quick Saves + Reading
            ->assertJsonPath('data.created.groups', 1)        // Later
            ->assertJsonPath('data.created.items', 2)
            ->assertJsonPath('data.created.tags', 1)
            ->assertJsonPath('data.skipped.items', 0)
            ->assertJsonPath('data.space_name', 'Imported');

        $this->assertSame(2, Item::where('organization_id', $orgB->id)->count());
        $grouped = Item::where('organization_id', $orgB->id)
            ->where('url', 'https://example.com/grouped')->firstOrFail();
        $this->assertSame('Later', $grouped->group->name);
        $this->assertSame('Reading', $grouped->collection->name);
        $this->assertTrue((bool) $grouped->is_starred);
        $this->assertSame(['research'], $grouped->tags->pluck('name')->all());

        // Re-importing the same file with dedupe on creates no new items.
        app('auth')->forgetGuards();
        $this->withToken($tokenB)->postJson('/api/v1/import/commit', [
            'format' => 'json', 'content' => $content,
        ])->assertOk()
            ->assertJsonPath('data.created.items', 0)
            ->assertJsonPath('data.skipped.items', 2);
        $this->assertSame(2, Item::where('organization_id', $orgB->id)->count());
    }

    public function test_netscape_parse_preview_and_commit(): void
    {
        $token = $this->signup();
        $org = $this->orgFor('alice@example.com');
        $html = <<<'HTML'
        <!DOCTYPE NETSCAPE-Bookmark-file-1>
        <META HTTP-EQUIV="Content-Type" CONTENT="text/html; charset=UTF-8">
        <TITLE>Bookmarks</TITLE>
        <H1>Bookmarks</H1>
        <DL><p>
            <DT><A HREF="https://example.com/root">Root Link</A>
            <DT><H3>Dev</H3>
            <DL><p>
                <DT><A HREF="https://example.com/docs" TAGS="php,laravel">Docs</A>
                <DD>Framework docs
                <DT><H3>Tools</H3>
                <DL><p>
                    <DT><A HREF="https://example.com/tool">Tool</A>
                </DL><p>
            </DL><p>
        </DL><p>
        HTML;

        $this->withToken($token)->postJson('/api/v1/import/preview', [
            'format' => 'html', 'content' => $html,
        ])->assertOk()
            ->assertJsonPath('data.format', 'html')
            ->assertJsonPath('data.counts.collections', 2)  // Bookmarks + Dev
            ->assertJsonPath('data.counts.groups', 1)       // Tools
            ->assertJsonPath('data.counts.items', 3)
            ->assertJsonPath('data.counts.tags', 2);

        $this->withToken($token)->postJson('/api/v1/import/commit', [
            'format' => 'html', 'content' => $html,
        ])->assertOk()
            ->assertJsonPath('data.created.items', 3)
            ->assertJsonPath('data.created.collections', 2)
            ->assertJsonPath('data.created.groups', 1);

        $tool = Item::where('organization_id', $org->id)
            ->where('url', 'https://example.com/tool')->firstOrFail();
        $this->assertSame('Dev', $tool->collection->name);
        $this->assertSame('Tools', $tool->group->name);

        $docs = Item::where('organization_id', $org->id)
            ->where('url', 'https://example.com/docs')->firstOrFail();
        $this->assertSame('Framework docs', $docs->description);
        $this->assertEqualsCanonicalizing(['php', 'laravel'], $docs->tags->pluck('name')->all());
    }

    public function test_csv_commit_dedupe_skips_duplicate_url(): void
    {
        $token = $this->signup();
        $org = $this->orgFor('alice@example.com');
        $space = Space::where('organization_id', $org->id)->firstOrFail();
        $collection = Collection::where('space_id', $space->id)->firstOrFail();
        Item::create([
            'organization_id' => $org->id, 'space_id' => $space->id,
            'collection_id' => $collection->id,
            'title' => 'Existing', 'url' => 'https://example.com/existing',
            'domain' => 'example.com',
        ]);

        $csv = "title,url,collection,group,description,tags\n"
            ."Existing Again,https://example.com/existing,Reading,Later,dupe,research\n"
            ."Fresh,https://example.com/fresh,Reading,Later,new one,research;php\n";

        // Import into the existing Personal space: no new space is created.
        $this->withToken($token)->postJson('/api/v1/import/commit', [
            'format' => 'csv', 'content' => $csv, 'space_id' => $space->id,
        ])->assertOk()
            ->assertJsonPath('data.created.spaces', 0)
            ->assertJsonPath('data.space_id', $space->id)
            ->assertJsonPath('data.created.items', 1)
            ->assertJsonPath('data.skipped.items', 1);

        $fresh = Item::where('organization_id', $org->id)
            ->where('url', 'https://example.com/fresh')->firstOrFail();
        $this->assertSame('Reading', $fresh->collection->name);
        $this->assertSame('Later', $fresh->group->name);
        $this->assertEqualsCanonicalizing(['research', 'php'], $fresh->tags->pluck('name')->all());
        $this->assertSame(2, Item::where('organization_id', $org->id)->count());

        // With dedupe off, the duplicate is imported as a second copy.
        $this->withToken($token)->postJson('/api/v1/import/commit', [
            'format' => 'csv', 'content' => $csv, 'space_id' => $space->id, 'dedupe' => false,
        ])->assertOk()
            ->assertJsonPath('data.created.items', 2)
            ->assertJsonPath('data.skipped.items', 0);
        $this->assertSame(4, Item::where('organization_id', $org->id)->count());
    }

    public function test_toby_json_commit(): void
    {
        $token = $this->signup();
        $toby = json_encode([
            'lists' => [
                ['title' => 'Reading List', 'cards' => [
                    ['title' => 'Card One', 'url' => 'https://example.com/card-one'],
                    ['customTitle' => 'Card Two', 'url' => 'https://example.com/card-two'],
                ]],
            ],
        ]);

        $this->withToken($token)->postJson('/api/v1/import/commit', [
            'format' => 'toby', 'content' => $toby,
        ])->assertOk()
            ->assertJsonPath('data.created.collections', 1)
            ->assertJsonPath('data.created.items', 2);

        $this->assertDatabaseHas('collections', ['name' => 'Reading List']);
        $this->assertDatabaseHas('items', ['title' => 'Card Two', 'url' => 'https://example.com/card-two']);
    }

    public function test_preview_creates_nothing(): void
    {
        $token = $this->signup();
        $before = [
            'spaces' => Space::count(),
            'collections' => Collection::count(),
            'groups' => Group::count(),
            'items' => Item::count(),
        ];

        $csv = "title,url,collection,group,description,tags\n"
            ."One,https://example.com/one,Reading,Later,,\n";
        $this->withToken($token)->postJson('/api/v1/import/preview', [
            'format' => 'csv', 'content' => $csv,
        ])->assertOk()->assertJsonPath('data.counts.items', 1);

        // Multipart upload preview also creates nothing.
        $file = UploadedFile::fake()->createWithContent('bookmarks.html',
            '<DL><p><DT><A HREF="https://example.com/two">Two</A></DL><p>');
        $this->withToken($token)->post('/api/v1/import/preview', ['file' => $file])
            ->assertOk()->assertJsonPath('data.counts.items', 1);

        $this->assertSame($before, [
            'spaces' => Space::count(),
            'collections' => Collection::count(),
            'groups' => Group::count(),
            'items' => Item::count(),
        ]);
    }

    public function test_unauthenticated_requests_are_rejected(): void
    {
        $this->postJson('/api/v1/import/preview', ['format' => 'csv', 'content' => "title,url\nA,https://example.com"])
            ->assertUnauthorized();
        $this->postJson('/api/v1/import/commit', ['format' => 'csv', 'content' => "title,url\nA,https://example.com"])
            ->assertUnauthorized();
        $this->getJson('/api/v1/export?format=json')->assertUnauthorized();
        $this->postJson('/api/v1/export', ['format' => 'json'])->assertUnauthorized();
        // Legacy path redirects to the SPA; the old web download
        // endpoint is gone (the SPA exports via /api/v1/export).
        $this->get('/import-export')->assertRedirect('/web/import-export');
        $this->get('/import-export/download?format=json')->assertNotFound();
    }

    public function test_export_html_and_markdown_contain_items(): void
    {
        $token = $this->signup();
        $this->seedWorkspace($this->orgFor('alice@example.com'));

        $html = $this->withToken($token)->get('/api/v1/export?format=html');
        $html->assertOk()->assertDownload();
        $this->assertStringContainsString('NETSCAPE-Bookmark-file-1', $html->getContent());
        $this->assertStringContainsString('https://example.com/grouped', $html->getContent());
        $this->assertStringContainsString('Grouped Article', $html->getContent());
        $this->assertStringContainsString('TAGS="research"', $html->getContent());

        $markdown = $this->withToken($token)->postJson('/api/v1/export', ['format' => 'markdown']);
        $markdown->assertOk()->assertDownload();
        $this->assertStringContainsString('## Work', $markdown->getContent());
        $this->assertStringContainsString('### Reading', $markdown->getContent());
        $this->assertStringContainsString('#### Later', $markdown->getContent());
        $this->assertStringContainsString('[Grouped Article](https://example.com/grouped)', $markdown->getContent());
        $this->assertStringContainsString('#research', $markdown->getContent());
    }

    public function test_invalid_import_and_export_requests_fail_honestly(): void
    {
        $token = $this->signup();

        $this->withToken($token)->postJson('/api/v1/import/preview', [
            'format' => 'json', 'content' => '{not json',
        ])->assertUnprocessable();

        $this->withToken($token)->postJson('/api/v1/import/commit', [
            'format' => 'csv', 'content' => "title,url\n",
        ])->assertUnprocessable();

        $this->withToken($token)->postJson('/api/v1/import/commit', [
            'format' => 'csv',
            'content' => "title,url\nA,https://example.com/a\n",
            'space_id' => '00000000-0000-4000-8000-000000000000',
        ])->assertUnprocessable();
        $this->assertSame(0, Item::count());

        $this->withToken($token)->getJson('/api/v1/export?format=xml')->assertUnprocessable();
    }

    public function test_web_preview_commit_and_download_flow(): void
    {
        $token = $this->signup();
        $this->createWebAppFixture();

        $this->get('/import-export')->assertRedirect('/web/import-export');
        $this->get('/web/import-export')->assertOk()->assertSee(self::WEBAPP_FIXTURE_MARKER);

        // No POST web endpoints; the SPA previews/commits via the API.
        $this->post('/import-export/preview', [])->assertNotFound();
        $this->post('/import-export/commit', [])->assertNotFound();

        $csv = "title,url,collection,group,description,tags\n"
            ."Web One,https://example.com/web-one,Reading,,,\n";
        $file = UploadedFile::fake()->createWithContent('import.csv', $csv);

        $this->withToken($token)->post('/api/v1/import/preview', ['file' => $file])
            ->assertOk()
            ->assertJsonPath('data.counts.items', 1);
        $this->assertSame(0, Item::count());

        $this->withToken($token)->postJson('/api/v1/import/commit', [
            'format' => 'csv', 'content' => $csv, 'dedupe' => true,
        ])->assertOk()
            ->assertJsonPath('data.created.items', 1);
        $this->assertDatabaseHas('items', ['title' => 'Web One', 'url' => 'https://example.com/web-one']);

        $download = $this->withToken($token)->get('/api/v1/export?format=json');
        $download->assertOk()->assertDownload();
        $this->assertStringContainsString('https://example.com/web-one', $download->getContent());
    }
}
