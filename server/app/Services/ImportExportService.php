<?php

namespace App\Services;

use App\Models\Collection;
use App\Models\Group;
use App\Models\Item;
use App\Models\Organization;
use App\Models\Space;
use App\Models\Tag;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Import/export for LetsMarkNow.
 *
 * Normalized import structure (all parsers return this shape):
 * [
 *   'format' => 'json'|'toby'|'html'|'csv',
 *   'spaces' => [
 *     ['name' => ?string, 'description' => ?string, 'collections' => [
 *        ['name' => string, 'description' => ?string,
 *         'groups' => [['name' => string, 'items' => [item, ...]], ...],
 *         'items' => [item, ...]],   // ungrouped items
 *        ...
 *     ], 'items' => [item, ...]],    // loose items directly under a space
 *     ...
 *   ],
 *   'counts' => ['spaces'=>int,'collections'=>int,'groups'=>int,'items'=>int,
 *                'tags'=>int,'invalid_items'=>int],
 * ]
 * item = ['title'=>string,'url'=>string,'description'=>?string,
 *         'is_starred'=>bool,'tags'=>string[]]
 *
 * A space with name === null is "implicit" (Netscape/CSV/Toby lists have no
 * space concept); commit() puts everything into the target space regardless.
 */
class ImportExportService
{
    public const IMPORT_FORMATS = ['auto', 'json', 'lmn', 'letsmarknow', 'toby', 'html', 'netscape', 'bookmarks', 'csv'];

    public const EXPORT_FORMATS = ['json', 'html', 'markdown', 'md'];

    // ------------------------------------------------------------------ parse

    public function parse(string $content, ?string $format = null, ?string $filename = null): array
    {
        $content = trim($content);
        if ($content === '') {
            throw new InvalidArgumentException('The import content is empty.');
        }

        $format = $this->normalizeFormat($format, $filename);
        if ($format === 'auto') {
            $format = $this->detectFormat($content);
        }

        return match ($format) {
            'json', 'lmn', 'letsmarknow' => $this->parseJson($content, 'json'),
            'toby' => $this->parseJson($content, 'toby'),
            'html', 'netscape', 'bookmarks' => $this->parseNetscape($content),
            'csv' => $this->parseCsv($content),
            default => throw new InvalidArgumentException(
                "Unsupported import format '{$format}'. Use one of: json, toby, html, csv."
            ),
        };
    }

    private function normalizeFormat(?string $format, ?string $filename): string
    {
        $format = strtolower(trim((string) $format));
        if ($format !== '' && $format !== 'auto') {
            return $format;
        }
        if ($filename) {
            $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
            return match ($ext) {
                'json' => 'json',
                'html', 'htm' => 'html',
                'csv' => 'csv',
                default => 'auto',
            };
        }
        return 'auto';
    }

    private function detectFormat(string $content): string
    {
        $first = $content[0];
        if ($first === '{' || $first === '[') {
            return 'json';
        }
        if (stripos($content, 'NETSCAPE-Bookmark-file') !== false
            || stripos($content, '<DT') !== false
            || stripos($content, '<A ') !== false
            || stripos($content, '<!DOCTYPE') !== false) {
            return 'html';
        }
        // CSV: first line is a header containing a url-ish column.
        $firstLine = strtolower(strtok($content, "\n") ?: '');
        if (str_contains($firstLine, ',') && (str_contains($firstLine, 'url') || str_contains($firstLine, 'title'))) {
            return 'csv';
        }
        throw new InvalidArgumentException('Could not detect the import format. Specify format as json, toby, html or csv.');
    }

    // ------------------------------------------------------------- JSON / Toby

    /**
     * One defensive JSON walker covers our own export format and Toby-style
     * exports, whose exact shape varies between versions:
     *   LMN:  {organization, spaces:[{name, collections:[{name,
     *           groups:[{name, items:[...]}], items:[...]}]}]}
     *   Toby: {lists|collections:[{title|name, cards|items:[{title,url}]}]}
     *         {spaces:[{title|name, lists|collections:[...]}]}
     *         [{title, cards:[...]}, ...]   (bare list of lists)
     * Unknown keys are ignored; items without a usable URL are counted as
     * invalid_items instead of aborting the whole import.
     */
    private function parseJson(string $content, string $formatLabel): array
    {
        $decoded = json_decode($content, true);
        if (! is_array($decoded)) {
            throw new InvalidArgumentException('The JSON content could not be decoded: '.json_last_error_msg());
        }
        // Tolerate our own API envelope being pasted back in.
        if (isset($decoded['data']) && is_array($decoded['data'])
            && (isset($decoded['data']['spaces']) || isset($decoded['data']['lists']) || isset($decoded['data']['collections']))) {
            $decoded = $decoded['data'];
        }

        $builder = new NormalizedBuilder();
        $this->walkJsonRoot($decoded, $builder);

        $normalized = $builder->build($formatLabel);
        if ($normalized['counts']['items'] === 0 && $normalized['counts']['collections'] === 0) {
            throw new InvalidArgumentException('No collections or items were found in the JSON content.');
        }
        return $normalized;
    }

    private function walkJsonRoot(array $root, NormalizedBuilder $builder): void
    {
        if (array_is_list($root)) {
            // Bare list: either a list of collections/lists, or a list of items.
            foreach ($root as $entry) {
                if (! is_array($entry)) {
                    continue;
                }
                if ($this->looksLikeItem($entry)) {
                    $builder->addItem(null, 'Imported', null, $this->normalizeItem($entry));
                } else {
                    $this->walkJsonCollection($entry, $builder, null);
                }
            }
            return;
        }

        $spaces = $this->firstArray($root, ['spaces', 'workspaces']);
        if ($spaces !== null) {
            foreach ($spaces as $space) {
                if (is_array($space)) {
                    $this->walkJsonSpace($space, $builder);
                }
            }
        }

        $collections = $this->firstArray($root, ['lists', 'collections']);
        if ($collections !== null) {
            foreach ($collections as $collection) {
                if (is_array($collection)) {
                    $this->walkJsonCollection($collection, $builder, null);
                }
            }
        }

        foreach ($this->firstArray($root, ['items', 'cards', 'bookmarks', 'links']) ?? [] as $item) {
            if (is_array($item)) {
                $builder->addItem(null, 'Imported', null, $this->normalizeItem($item));
            }
        }

        if ($spaces === null && $collections === null && ! isset($root['items'], $root['cards'])) {
            // Maybe the root itself is a single space or collection.
            if ($this->firstArray($root, ['groups', 'sections']) !== null || $this->looksLikeCollection($root)) {
                $this->walkJsonCollection($root, $builder, null);
            }
        }
    }

    private function walkJsonSpace(array $space, NormalizedBuilder $builder): void
    {
        $spaceName = $this->pickString($space, ['name', 'title', 'label']) ?: 'Imported Space';
        $builder->ensureSpace($spaceName, $this->pickString($space, ['description']));

        foreach ($this->firstArray($space, ['collections', 'lists']) ?? [] as $collection) {
            if (is_array($collection)) {
                $this->walkJsonCollection($collection, $builder, $spaceName);
            }
        }
        foreach ($this->firstArray($space, ['items', 'cards', 'bookmarks', 'links']) ?? [] as $item) {
            if (is_array($item)) {
                $builder->addLooseItem($spaceName, $this->normalizeItem($item));
            }
        }
    }

    private function walkJsonCollection(array $collection, NormalizedBuilder $builder, ?string $spaceName): void
    {
        $name = $this->pickString($collection, ['name', 'title', 'label']) ?: 'Imported';
        $builder->ensureCollection($spaceName, $name, $this->pickString($collection, ['description']));

        foreach ($this->firstArray($collection, ['groups', 'sections']) ?? [] as $group) {
            if (! is_array($group)) {
                continue;
            }
            $groupName = $this->pickString($group, ['name', 'title', 'label']) ?: 'Group';
            $builder->ensureGroup($spaceName, $name, $groupName);
            foreach ($this->firstArray($group, ['items', 'cards', 'bookmarks', 'links']) ?? [] as $item) {
                if (is_array($item)) {
                    $builder->addItem($spaceName, $name, $groupName, $this->normalizeItem($item));
                }
            }
        }

        // Nested collections (some Toby variants nest lists): flatten into groups.
        foreach ($this->firstArray($collection, ['collections', 'lists']) ?? [] as $nested) {
            if (! is_array($nested)) {
                continue;
            }
            $groupName = $this->pickString($nested, ['name', 'title', 'label']) ?: 'Group';
            $builder->ensureGroup($spaceName, $name, $groupName);
            foreach ($this->firstArray($nested, ['items', 'cards', 'bookmarks', 'links']) ?? [] as $item) {
                if (is_array($item)) {
                    $builder->addItem($spaceName, $name, $groupName, $this->normalizeItem($item));
                }
            }
        }

        foreach ($this->firstArray($collection, ['items', 'cards', 'bookmarks', 'links']) ?? [] as $item) {
            if (is_array($item)) {
                $builder->addItem($spaceName, $name, null, $this->normalizeItem($item));
            }
        }
    }

    private function looksLikeItem(array $entry): bool
    {
        return $this->pickString($entry, ['url', 'href', 'link']) !== null
            && $this->firstArray($entry, ['items', 'cards', 'collections', 'lists', 'groups']) === null;
    }

    private function looksLikeCollection(array $entry): bool
    {
        return $this->firstArray($entry, ['items', 'cards', 'bookmarks', 'links']) !== null;
    }

    private function normalizeItem(array $raw): array
    {
        $url = trim((string) ($this->pickString($raw, ['url', 'href', 'link']) ?? ''));
        $title = $this->pickString($raw, ['title', 'name', 'customTitle', 'custom_title', 'label']);
        $tags = [];
        $rawTags = $raw['tags'] ?? null;
        if (is_string($rawTags)) {
            $tags = preg_split('/[,;|]/', $rawTags) ?: [];
        } elseif (is_array($rawTags)) {
            foreach ($rawTags as $tag) {
                $tags[] = is_array($tag) ? ($this->pickString($tag, ['name', 'title', 'label']) ?? '') : (string) $tag;
            }
        }

        return [
            'title' => $title !== null && $title !== '' ? $title : $url,
            'url' => $url,
            'description' => $this->pickString($raw, ['description', 'notes', 'note']),
            'is_starred' => (bool) ($raw['is_starred'] ?? $raw['starred'] ?? $raw['isStarred'] ?? $raw['favorite'] ?? $raw['is_favorite'] ?? false),
            'tags' => array_values(array_filter(array_map(fn ($t) => trim((string) $t), $tags))),
        ];
    }

    private function pickString(array $arr, array $keys): ?string
    {
        foreach ($keys as $key) {
            if (isset($arr[$key]) && is_string($arr[$key]) && trim($arr[$key]) !== '') {
                return trim($arr[$key]);
            }
            if (isset($arr[$key]) && (is_int($arr[$key]) || is_float($arr[$key]))) {
                return (string) $arr[$key];
            }
        }
        return null;
    }

    private function firstArray(array $arr, array $keys): ?array
    {
        foreach ($keys as $key) {
            if (isset($arr[$key]) && is_array($arr[$key])) {
                return $arr[$key];
            }
        }
        return null;
    }

    // ---------------------------------------------------------------- Netscape

    /**
     * Netscape bookmark HTML (Chrome/Firefox export). Folder nesting maps to
     * collection (depth 1) -> group (depth 2); deeper folders flatten into a
     * group named "Parent / Child". Root-level links land in "Bookmarks".
     */
    private function parseNetscape(string $content): array
    {
        $pattern = '/<DT>\s*<H3\b[^>]*>(.*?)<\/H3>'
            .'|<DT>\s*<A\b([^>]*)>(.*?)<\/A>'
            .'|<DD>([^\r\n<]*)'
            .'|(<\/DL\s*>)'
            .'|(<DL\b[^>]*>)/is';

        if (! preg_match_all($pattern, $content, $matches, PREG_SET_ORDER)) {
            throw new InvalidArgumentException('No bookmarks were found in the HTML content.');
        }

        $flat = [];          // [['path'=>[folder,...], 'item'=>[...]], ...]
        $stack = [];         // folder names, null for the root <DL>
        $pendingFolder = null;
        $sawLink = false;

        foreach ($matches as $m) {
            $token = $m[0];
            if (stripos($token, '<H3') !== false) {
                $pendingFolder = $this->cleanText($m[1] ?? '') ?: 'Folder';
            } elseif (stripos($token, '<A ') !== false || stripos($token, "<A\t") !== false) {
                $attrs = $m[2] ?? '';
                $href = $this->attrValue($attrs, 'HREF');
                if ($href === null || $href === '') {
                    continue;
                }
                $sawLink = true;
                $tagsAttr = $this->attrValue($attrs, 'TAGS');
                $flat[] = [
                    'path' => array_values(array_filter($stack, fn ($v) => $v !== null)),
                    'item' => [
                        'title' => $this->cleanText($m[3] ?? '') ?: $href,
                        'url' => trim(html_entity_decode($href, ENT_QUOTES | ENT_HTML5, 'UTF-8')),
                        'description' => null,
                        'is_starred' => false,
                        'tags' => $tagsAttr ? array_values(array_filter(array_map('trim', explode(',', $tagsAttr)))) : [],
                    ],
                ];
            } elseif (stripos($token, '<DD') !== false) {
                $desc = $this->cleanText($m[4] ?? '');
                if ($desc !== '' && $flat !== []) {
                    $flat[array_key_last($flat)]['item']['description'] = $desc;
                }
            } elseif (stripos($token, '</DL') !== false) {
                array_pop($stack);
            } elseif (stripos($token, '<DL') !== false) {
                $stack[] = $pendingFolder;
                $pendingFolder = null;
            }
        }

        if (! $sawLink) {
            throw new InvalidArgumentException('No bookmark links were found in the HTML content.');
        }

        $builder = new NormalizedBuilder();
        foreach ($flat as $entry) {
            $path = $entry['path'];
            $collection = $path[0] ?? 'Bookmarks';
            $group = count($path) > 1 ? implode(' / ', array_slice($path, 1)) : null;
            $builder->addItem(null, $collection, $group, $entry['item']);
        }
        return $builder->build('html');
    }

    private function attrValue(string $attrs, string $name): ?string
    {
        if (preg_match('/\b'.preg_quote($name, '/').'\s*=\s*"([^"]*)"/i', $attrs, $m)) {
            return $m[1];
        }
        if (preg_match("/\\b".preg_quote($name, '/')."\\s*=\\s*'([^']*)'/i", $attrs, $m)) {
            return $m[1];
        }
        return null;
    }

    private function cleanText(string $text): string
    {
        return trim(html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    // --------------------------------------------------------------------- CSV

    /** CSV with header: title,url,collection,group,description,tags (space,is_starred also honoured). */
    private function parseCsv(string $content): array
    {
        $stream = fopen('php://temp', 'r+');
        fwrite($stream, $content);
        rewind($stream);

        $rows = [];
        while (($row = fgetcsv($stream)) !== false) {
            if ($row === [null] || $row === ['']) {
                continue;
            }
            $rows[] = array_map(fn ($v) => trim((string) $v), $row);
        }
        fclose($stream);

        if ($rows === []) {
            throw new InvalidArgumentException('The CSV content is empty.');
        }

        $header = array_map(fn ($h) => strtolower(str_replace([' ', '-'], '_', $h)), $rows[0]);
        $aliases = [
            'title' => ['title', 'name', 'label'],
            'url' => ['url', 'href', 'link'],
            'collection' => ['collection', 'list', 'folder'],
            'group' => ['group', 'section'],
            'description' => ['description', 'notes', 'note'],
            'tags' => ['tags', 'tag'],
            'space' => ['space', 'workspace'],
            'is_starred' => ['is_starred', 'starred', 'favorite'],
        ];
        $columns = [];
        foreach ($aliases as $field => $names) {
            foreach ($names as $name) {
                $idx = array_search($name, $header, true);
                if ($idx !== false) {
                    $columns[$field] = $idx;
                    break;
                }
            }
        }

        if (! isset($columns['url'])) {
            // No recognizable header: assume positional title,url,... if row 1 looks like data.
            if (isset($rows[0][1]) && preg_match('#^https?://#i', $rows[0][1])) {
                $columns = ['title' => 0, 'url' => 1, 'collection' => 2, 'group' => 3, 'description' => 4, 'tags' => 5];
            } else {
                throw new InvalidArgumentException('The CSV header must include a url column (expected: title,url,collection,group,description,tags).');
            }
        } else {
            array_shift($rows); // drop header
        }

        $builder = new NormalizedBuilder();
        $get = fn (array $row, string $field) => isset($columns[$field]) ? ($row[$columns[$field]] ?? '') : '';
        foreach ($rows as $row) {
            $url = $get($row, 'url');
            $space = $get($row, 'space') ?: null;
            $collection = $get($row, 'collection') ?: 'Imported';
            $group = $get($row, 'group') ?: null;
            $tagsRaw = $get($row, 'tags');
            $builder->addItem($space, $collection, $group, [
                'title' => $get($row, 'title') ?: $url,
                'url' => $url,
                'description' => $get($row, 'description') ?: null,
                'is_starred' => in_array(strtolower($get($row, 'is_starred')), ['1', 'true', 'yes', 'y'], true),
                'tags' => $tagsRaw === '' ? [] : array_values(array_filter(array_map('trim', preg_split('/[;|]/', $tagsRaw) ?: []))),
            ]);
        }

        $normalized = $builder->build('csv');
        if ($normalized['counts']['items'] === 0) {
            throw new InvalidArgumentException('No valid rows (with a url) were found in the CSV content.');
        }
        return $normalized;
    }

    // ----------------------------------------------------------------- preview

    /** Counts + structure summary (names and per-node item counts, no item bodies). */
    public function summarize(array $normalized): array
    {
        $spaces = [];
        foreach ($normalized['spaces'] as $space) {
            $collections = [];
            foreach ($space['collections'] as $collection) {
                $groups = [];
                $grouped = 0;
                foreach ($collection['groups'] as $group) {
                    $groups[] = ['name' => $group['name'], 'items' => count($group['items'])];
                    $grouped += count($group['items']);
                }
                $collections[] = [
                    'name' => $collection['name'],
                    'groups' => $groups,
                    'ungrouped_items' => count($collection['items']),
                    'items' => $grouped + count($collection['items']),
                ];
            }
            $spaces[] = [
                'name' => $space['name'],
                'collections' => $collections,
                'loose_items' => count($space['items']),
            ];
        }

        return [
            'format' => $normalized['format'],
            'counts' => $normalized['counts'],
            'structure' => ['spaces' => $spaces],
        ];
    }

    // ------------------------------------------------------------------ commit

    /**
     * Create the normalized structure inside $org. Everything lands in
     * $spaceId when given, otherwise in a newly created "Imported" space.
     * Collections/groups are reused by name within their parent so a repeat
     * import does not pile up empty duplicates. With $dedupe, items whose URL
     * already exists anywhere in the org (or earlier in this import) are
     * skipped and counted, never silently merged.
     */
    public function import(Organization $org, User $user, array $normalized, ?string $spaceId = null, bool $dedupe = true): array
    {
        return DB::transaction(function () use ($org, $user, $normalized, $spaceId, $dedupe) {
            $created = ['spaces' => 0, 'collections' => 0, 'groups' => 0, 'items' => 0, 'tags' => 0];
            $skippedItems = 0;

            if ($spaceId !== null && $spaceId !== '') {
                $space = Space::where('id', $spaceId)->where('organization_id', $org->id)->first();
                if (! $space) {
                    throw new InvalidArgumentException('The target space was not found in this organization.');
                }
            } else {
                $space = Space::create([
                    'organization_id' => $org->id,
                    'name' => 'Imported',
                    'slug' => $this->uniqueSlug(Space::class, $org->id, 'imported'),
                    'position' => Space::where('organization_id', $org->id)->count(),
                    'visibility' => 'private',
                ]);
                $created['spaces'] = 1;
            }

            $knownUrls = [];
            if ($dedupe) {
                foreach (Item::where('organization_id', $org->id)->pluck('url') as $existing) {
                    $knownUrls[$this->normalizeUrl($existing)] = true;
                }
            }

            $collectionCache = [];
            $groupCache = [];
            $tagCache = [];
            $positionCache = [];

            $resolveCollection = function (string $name, ?string $description) use ($org, $space, &$collectionCache, &$created) {
                $key = mb_strtolower($name);
                if (isset($collectionCache[$key])) {
                    return $collectionCache[$key];
                }
                $collection = Collection::where('space_id', $space->id)
                    ->where('organization_id', $org->id)
                    ->whereRaw('LOWER(name) = ?', [$key])
                    ->first();
                if (! $collection) {
                    $collection = Collection::create([
                        'organization_id' => $org->id,
                        'space_id' => $space->id,
                        'name' => Str::limit($name, 255, ''),
                        'slug' => Str::slug($name) ?: null,
                        'description' => $description,
                        'position' => Collection::where('space_id', $space->id)->count(),
                    ]);
                    $created['collections']++;
                }
                return $collectionCache[$key] = $collection;
            };

            $resolveGroup = function (Collection $collection, string $name) use ($org, $space, &$groupCache, &$created) {
                $key = $collection->id.'|'.mb_strtolower($name);
                if (isset($groupCache[$key])) {
                    return $groupCache[$key];
                }
                $group = Group::where('collection_id', $collection->id)
                    ->where('organization_id', $org->id)
                    ->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])
                    ->first();
                if (! $group) {
                    $group = Group::create([
                        'organization_id' => $org->id,
                        'space_id' => $space->id,
                        'collection_id' => $collection->id,
                        'name' => Str::limit($name, 255, ''),
                        'position' => Group::where('collection_id', $collection->id)->count(),
                    ]);
                    $created['groups']++;
                }
                return $groupCache[$key] = $group;
            };

            $createItem = function (Collection $collection, ?Group $group, array $raw) use (
                $org, $space, $user, $dedupe, &$knownUrls, &$created, &$skippedItems, &$tagCache, &$positionCache
            ) {
                $url = trim($raw['url']);
                $normalizedUrl = $this->normalizeUrl($url);
                if ($dedupe && isset($knownUrls[$normalizedUrl])) {
                    $skippedItems++;
                    return;
                }
                $knownUrls[$normalizedUrl] = true;

                $positionCache[$collection->id] ??= Item::where('collection_id', $collection->id)->count();
                $item = Item::create([
                    'organization_id' => $org->id,
                    'space_id' => $space->id,
                    'collection_id' => $collection->id,
                    'group_id' => $group?->id,
                    'title' => Str::limit($raw['title'] !== '' ? $raw['title'] : $url, 255, ''),
                    'url' => $url,
                    'domain' => parse_url($url, PHP_URL_HOST) ?: '',
                    'description' => $raw['description'] ?? null,
                    'is_starred' => (bool) ($raw['is_starred'] ?? false),
                    'source' => 'import',
                    'position' => $positionCache[$collection->id]++,
                ]);
                $created['items']++;

                foreach ($raw['tags'] ?? [] as $tagName) {
                    $slug = Str::slug($tagName);
                    if ($slug === '') {
                        continue;
                    }
                    if (! isset($tagCache[$slug])) {
                        $tag = Tag::where('organization_id', $org->id)->where('slug', $slug)->first();
                        if (! $tag) {
                            $tag = Tag::create([
                                'organization_id' => $org->id,
                                'created_by' => $user->id,
                                'name' => Str::limit($tagName, 255, ''),
                                'slug' => $slug,
                            ]);
                            $created['tags']++;
                        }
                        $tagCache[$slug] = $tag;
                    }
                    $item->tags()->syncWithoutDetaching([$tagCache[$slug]->id]);
                }
            };

            foreach ($normalized['spaces'] as $spaceNode) {
                foreach ($spaceNode['collections'] as $collectionNode) {
                    $collection = $resolveCollection($collectionNode['name'], $collectionNode['description'] ?? null);
                    foreach ($collectionNode['groups'] as $groupNode) {
                        $group = $resolveGroup($collection, $groupNode['name']);
                        foreach ($groupNode['items'] as $raw) {
                            $createItem($collection, $group, $raw);
                        }
                    }
                    foreach ($collectionNode['items'] as $raw) {
                        $createItem($collection, null, $raw);
                    }
                }
                if ($spaceNode['items'] !== []) {
                    $collection = $resolveCollection('Imported', null);
                    foreach ($spaceNode['items'] as $raw) {
                        $createItem($collection, null, $raw);
                    }
                }
            }

            foreach ($tagCache as $tag) {
                $tag->update(['usage_count' => $tag->items()->count()]);
            }

            return [
                'space_id' => $space->id,
                'space_name' => $space->name,
                'created' => $created,
                'skipped' => [
                    'items' => $skippedItems,
                    'invalid_items' => $normalized['counts']['invalid_items'] ?? 0,
                ],
                'counts' => $normalized['counts'],
            ];
        });
    }

    private function uniqueSlug(string $model, string $orgId, string $base): string
    {
        $slug = $base;
        $i = 2;
        while ($model::where('organization_id', $orgId)->where('slug', $slug)->exists()) {
            $slug = $base.'-'.$i++;
        }
        return $slug;
    }

    private function normalizeUrl(string $url): string
    {
        $url = trim($url);
        $parts = parse_url($url);
        if ($parts === false || empty($parts['host'])) {
            return mb_strtolower(rtrim($url, '/'));
        }
        $scheme = strtolower($parts['scheme'] ?? 'https');
        $host = strtolower($parts['host']);
        $port = isset($parts['port']) ? ':'.$parts['port'] : '';
        $path = rtrim($parts['path'] ?? '', '/');
        $query = isset($parts['query']) ? '?'.$parts['query'] : '';
        return "{$scheme}://{$host}{$port}{$path}{$query}";
    }

    // ------------------------------------------------------------------ export

    /** LMN export structure for one organization (org-scoped, tags included). */
    public function exportData(Organization $org): array
    {
        $spaces = Space::where('organization_id', $org->id)
            ->with(['collections.groups.items.tags', 'collections.items.tags'])
            ->orderBy('position')->get();

        $itemNode = fn (Item $item) => [
            'title' => $item->title,
            'url' => $item->url,
            'description' => $item->description,
            'is_starred' => (bool) $item->is_starred,
            'tags' => $item->tags->pluck('name')->values()->all(),
        ];

        $spaceNodes = [];
        $seenItemIds = [];
        foreach ($spaces as $space) {
            $collectionNodes = [];
            foreach ($space->collections as $collection) {
                $groupNodes = [];
                foreach ($collection->groups as $group) {
                    $groupItems = [];
                    foreach ($group->items as $item) {
                        $groupItems[] = $itemNode($item);
                        $seenItemIds[$item->id] = true;
                    }
                    $groupNodes[] = ['name' => $group->name, 'items' => $groupItems];
                }
                $ungrouped = [];
                foreach ($collection->items as $item) {
                    if ($item->group_id === null) {
                        $ungrouped[] = $itemNode($item);
                        $seenItemIds[$item->id] = true;
                    }
                }
                $collectionNodes[] = [
                    'name' => $collection->name,
                    'description' => $collection->description,
                    'is_starred' => (bool) $collection->is_starred,
                    'groups' => $groupNodes,
                    'items' => $ungrouped,
                ];
            }
            $spaceNodes[] = [
                'name' => $space->name,
                'description' => $space->description,
                'is_starred' => (bool) $space->is_starred,
                'collections' => $collectionNodes,
            ];
        }

        // Orphan items (no collection, or a collection outside these spaces)
        // must not silently vanish from the export.
        $orphans = Item::where('organization_id', $org->id)->with('tags')
            ->orderBy('position')->get()
            ->reject(fn (Item $item) => isset($seenItemIds[$item->id]));
        if ($orphans->isNotEmpty()) {
            $spaceNodes[] = [
                'name' => 'Uncategorized',
                'description' => null,
                'is_starred' => false,
                'collections' => [[
                    'name' => 'Uncategorized',
                    'description' => null,
                    'is_starred' => false,
                    'groups' => [],
                    'items' => $orphans->map($itemNode)->values()->all(),
                ]],
            ];
        }

        return [
            'format' => 'letsmarknow',
            'version' => 1,
            'exported_at' => now()->toIso8601String(),
            'organization' => ['name' => $org->name],
            'spaces' => $spaceNodes,
        ];
    }

    /** @return array{content:string, content_type:string, filename:string} */
    public function renderExport(Organization $org, string $format): array
    {
        $format = strtolower(trim($format)) ?: 'json';
        if ($format === 'md') {
            $format = 'markdown';
        }
        if (! in_array($format, ['json', 'html', 'markdown'], true)) {
            throw new InvalidArgumentException("Unsupported export format '{$format}'. Use one of: json, html, markdown.");
        }

        $data = $this->exportData($org);
        $stamp = now()->format('Y-m-d');

        return match ($format) {
            'json' => [
                'content' => json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n",
                'content_type' => 'application/json',
                'filename' => "letsmarknow-export-{$stamp}.json",
            ],
            'html' => [
                'content' => $this->renderNetscape($data),
                'content_type' => 'text/html; charset=UTF-8',
                'filename' => "letsmarknow-bookmarks-{$stamp}.html",
            ],
            'markdown' => [
                'content' => $this->renderMarkdown($data),
                'content_type' => 'text/markdown; charset=UTF-8',
                'filename' => "letsmarknow-export-{$stamp}.md",
            ],
        };
    }

    private function renderNetscape(array $data): string
    {
        $esc = fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
        $lines = [
            '<!DOCTYPE NETSCAPE-Bookmark-file-1>',
            '<!-- This is an automatically generated file. It will be read and overwritten. DO NOT EDIT! -->',
            '<META HTTP-EQUIV="Content-Type" CONTENT="text/html; charset=UTF-8">',
            '<TITLE>Bookmarks</TITLE>',
            '<H1>Bookmarks</H1>',
            '<DL><p>',
        ];

        $renderItems = function (array $items, int $depth) use (&$lines, $esc) {
            $indent = str_repeat('    ', $depth);
            foreach ($items as $item) {
                $tags = $item['tags'] !== [] ? ' TAGS="'.$esc(implode(',', $item['tags'])).'"' : '';
                $lines[] = $indent.'<DT><A HREF="'.$esc($item['url']).'"'.$tags.'>'.$esc($item['title']).'</A>';
                if (! empty($item['description'])) {
                    $lines[] = $indent.'<DD>'.$esc($item['description']);
                }
            }
        };
        $openFolder = function (string $name, int $depth) use (&$lines, $esc) {
            $indent = str_repeat('    ', $depth);
            $lines[] = $indent.'<DT><H3>'.$esc($name).'</H3>';
            $lines[] = $indent.'<DL><p>';
        };
        $closeFolder = function (int $depth) use (&$lines) {
            $lines[] = str_repeat('    ', $depth).'</DL><p>';
        };

        foreach ($data['spaces'] as $space) {
            $openFolder($space['name'], 1);
            foreach ($space['collections'] as $collection) {
                $openFolder($collection['name'], 2);
                foreach ($collection['groups'] as $group) {
                    $openFolder($group['name'], 3);
                    $renderItems($group['items'], 4);
                    $closeFolder(3);
                }
                $renderItems($collection['items'], 3);
                $closeFolder(2);
            }
            $closeFolder(1);
        }
        $lines[] = '</DL><p>';

        return implode("\n", $lines)."\n";
    }

    private function renderMarkdown(array $data): string
    {
        $lines = ['# '.$data['organization']['name'], ''];
        $renderItems = function (array $items) use (&$lines) {
            foreach ($items as $item) {
                $title = str_replace(['[', ']'], ['\\[', '\\]'], $item['title']);
                $line = "- [{$title}]({$item['url']})";
                if (! empty($item['description'])) {
                    $line .= ' — '.$item['description'];
                }
                foreach ($item['tags'] as $tag) {
                    $line .= ' #'.preg_replace('/\s+/', '-', $tag);
                }
                $lines[] = $line;
            }
            if ($items !== []) {
                $lines[] = '';
            }
        };

        foreach ($data['spaces'] as $space) {
            $lines[] = '## '.$space['name'];
            $lines[] = '';
            foreach ($space['collections'] as $collection) {
                $lines[] = '### '.$collection['name'];
                $lines[] = '';
                foreach ($collection['groups'] as $group) {
                    $lines[] = '#### '.$group['name'];
                    $lines[] = '';
                    $renderItems($group['items']);
                }
                $renderItems($collection['items']);
            }
        }

        return implode("\n", $lines)."\n";
    }
}

/**
 * Mutable accumulator for the normalized structure. Same-named spaces /
 * collections / groups merge (case-insensitive); items with no usable URL
 * are counted as invalid instead of being added.
 *
 * @internal
 */
class NormalizedBuilder
{
    private array $spaces = [];       // key => space node
    private array $collectionKeys = []; // "spaceKey|name" => [spaceKey, collectionKey]
    private int $invalidItems = 0;

    private function spaceKey(?string $name): string
    {
        return $name === null ? "\0implicit" : mb_strtolower($name);
    }

    public function ensureSpace(?string $name, ?string $description = null): string
    {
        $key = $this->spaceKey($name);
        if (! isset($this->spaces[$key])) {
            $this->spaces[$key] = [
                'name' => $name,
                'description' => $description,
                'collections' => [],
                'items' => [],
            ];
        }
        return $key;
    }

    public function ensureCollection(?string $spaceName, string $name, ?string $description = null): void
    {
        $spaceKey = $this->ensureSpace($spaceName);
        $collectionKey = mb_strtolower($name);
        if (! isset($this->spaces[$spaceKey]['collections'][$collectionKey])) {
            $this->spaces[$spaceKey]['collections'][$collectionKey] = [
                'name' => $name,
                'description' => $description,
                'groups' => [],
                'items' => [],
            ];
        }
    }

    public function ensureGroup(?string $spaceName, string $collectionName, string $groupName): void
    {
        $this->ensureCollection($spaceName, $collectionName);
        $spaceKey = $this->spaceKey($spaceName);
        $collectionKey = mb_strtolower($collectionName);
        $groupKey = mb_strtolower($groupName);
        if (! isset($this->spaces[$spaceKey]['collections'][$collectionKey]['groups'][$groupKey])) {
            $this->spaces[$spaceKey]['collections'][$collectionKey]['groups'][$groupKey] = [
                'name' => $groupName,
                'items' => [],
            ];
        }
    }

    public function addItem(?string $spaceName, string $collectionName, ?string $groupName, array $item): void
    {
        if (! $this->isUsableItem($item)) {
            $this->invalidItems++;
            return;
        }
        if ($groupName !== null && $groupName !== '') {
            $this->ensureGroup($spaceName, $collectionName, $groupName);
            $this->spaces[$this->spaceKey($spaceName)]['collections'][mb_strtolower($collectionName)]
                ['groups'][mb_strtolower($groupName)]['items'][] = $item;
        } else {
            $this->ensureCollection($spaceName, $collectionName);
            $this->spaces[$this->spaceKey($spaceName)]['collections'][mb_strtolower($collectionName)]
                ['items'][] = $item;
        }
    }

    public function addLooseItem(?string $spaceName, array $item): void
    {
        if (! $this->isUsableItem($item)) {
            $this->invalidItems++;
            return;
        }
        $this->ensureSpace($spaceName);
        $this->spaces[$this->spaceKey($spaceName)]['items'][] = $item;
    }

    private function isUsableItem(array $item): bool
    {
        $url = trim((string) ($item['url'] ?? ''));
        if ($url === '' || mb_strlen($url) > 2048) {
            return false;
        }
        // Only web URLs; bookmarklets (javascript:) and place: pseudo-URLs are dropped.
        return (bool) preg_match('#^(https?|ftp)://#i', $url);
    }

    public function build(string $format): array
    {
        $spaces = [];
        $counts = ['spaces' => 0, 'collections' => 0, 'groups' => 0, 'items' => 0, 'tags' => 0];
        $tagNames = [];

        foreach ($this->spaces as $space) {
            $collections = [];
            foreach ($space['collections'] as $collection) {
                $groups = [];
                foreach ($collection['groups'] as $group) {
                    $groups[] = $group;
                    $counts['groups']++;
                    $counts['items'] += count($group['items']);
                    foreach ($group['items'] as $item) {
                        foreach ($item['tags'] as $tag) {
                            $tagNames[mb_strtolower($tag)] = true;
                        }
                    }
                }
                $collections[] = [
                    'name' => $collection['name'],
                    'description' => $collection['description'],
                    'groups' => $groups,
                    'items' => $collection['items'],
                ];
                $counts['collections']++;
                $counts['items'] += count($collection['items']);
                foreach ($collection['items'] as $item) {
                    foreach ($item['tags'] as $tag) {
                        $tagNames[mb_strtolower($tag)] = true;
                    }
                }
            }
            $spaces[] = [
                'name' => $space['name'],
                'description' => $space['description'],
                'collections' => $collections,
                'items' => $space['items'],
            ];
            if ($space['name'] !== null) {
                $counts['spaces']++;
            }
            $counts['items'] += count($space['items']);
            foreach ($space['items'] as $item) {
                foreach ($item['tags'] as $tag) {
                    $tagNames[mb_strtolower($tag)] = true;
                }
            }
        }

        $counts['tags'] = count($tagNames);
        $counts['invalid_items'] = $this->invalidItems;

        return ['format' => $format, 'spaces' => $spaces, 'counts' => $counts];
    }
}
