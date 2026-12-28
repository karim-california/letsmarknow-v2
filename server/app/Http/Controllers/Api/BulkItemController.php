<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\ScopesToOrganization;
use App\Http\Controllers\Controller;
use App\Models\Collection;
use App\Models\Group;
use App\Models\Item;
use App\Models\Tag;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class BulkItemController extends Controller
{
    use ScopesToOrganization;

    /**
     * POST v1/bulk/items {operations: [{action: create|move|delete|star|unstar|tag, ...}]}
     * All-or-nothing: any invalid operation rolls the whole batch back with 422.
     */
    public function store(Request $request): JsonResponse
    {
        $org = $this->activeOrganization($request);
        $request->validate([
            'operations' => ['required', 'array', 'min:1'],
            'operations.*.action' => ['required', 'in:create,move,delete,star,unstar,tag'],
        ]);
        // Read operations from input: validated() would strip unruled per-op fields.
        $operations = $request->input('operations');

        $results = DB::transaction(function () use ($operations, $org, $request) {
            $results = [];
            foreach ($operations as $index => $op) {
                $results[] = $this->runOperation($org->id, $request->user()->id, $op, $index);
            }

            return $results;
        });

        return response()->json(['data' => ['results' => $results]]);
    }

    private function runOperation(string $orgId, string $userId, array $op, int $index): array
    {
        $action = $op['action'];

        if ($action === 'create') {
            [$collection, $group] = $this->resolveTarget($orgId, $op, $index);
            $url = $op['url'] ?? null;
            if (! $url || ! filter_var($url, FILTER_VALIDATE_URL)) {
                $this->fail($index, 'A valid url is required to create an item.');
            }
            $item = Item::create([
                'organization_id' => $orgId,
                'space_id' => $collection?->space_id,
                'collection_id' => $collection?->id,
                'group_id' => $group?->id,
                'title' => $op['title'] ?? $url,
                'url' => $url,
                'domain' => parse_url($url, PHP_URL_HOST) ?: '',
                'description' => $op['description'] ?? null,
                'favicon_url' => $op['favicon_url'] ?? null,
                'color' => $op['color'] ?? '#6366f1',
                'is_starred' => (bool) ($op['is_starred'] ?? false),
                'source' => $op['source'] ?? 'bulk',
                'position' => $op['position'] ?? Item::where('collection_id', $collection?->id)->count(),
            ]);

            return $this->result($index, $action, $item);
        }

        $item = $this->resolveItem($orgId, $op, $index);

        switch ($action) {
            case 'delete':
                $item->delete();
                break;
            case 'star':
                $item->update(['is_starred' => true]);
                break;
            case 'unstar':
                $item->update(['is_starred' => false]);
                break;
            case 'move':
                [$collection, $group] = $this->resolveTarget($orgId, $op, $index);
                $item->update([
                    'space_id' => $collection?->space_id,
                    'collection_id' => $collection?->id,
                    'group_id' => $group?->id,
                ]);
                break;
            case 'tag':
                $tag = $this->resolveTag($orgId, $userId, $op, $index);
                $item->tags()->syncWithoutDetaching([$tag->id]);
                $tag->update(['usage_count' => $tag->items()->count()]);
                $item->load('tags');
                break;
        }

        return $this->result($index, $action, $item->fresh() ?? $item);
    }

    /** @return array{0: ?Collection, 1: ?Group} */
    private function resolveTarget(string $orgId, array $op, int $index): array
    {
        $collection = null;
        $group = null;

        if (! empty($op['group_id'])) {
            $group = Group::where('id', $op['group_id'])
                ->where('organization_id', $orgId)->first();
            if (! $group) {
                $this->fail($index, 'Group not found in this organization.');
            }
            $collection = $group->collection;
        }
        if (! empty($op['collection_id'])) {
            $collection = Collection::where('id', $op['collection_id'])
                ->where('organization_id', $orgId)->first();
            if (! $collection) {
                $this->fail($index, 'Collection not found in this organization.');
            }
            if ($group && $group->collection_id !== $collection->id) {
                $this->fail($index, 'Group does not belong to the given collection.');
            }
        }
        if (! $collection && ! $group) {
            $this->fail($index, 'collection_id or group_id is required.');
        }

        return [$collection, $group];
    }

    private function resolveItem(string $orgId, array $op, int $index): Item
    {
        $id = $op['item_id'] ?? $op['id'] ?? null;
        if (! $id) {
            $this->fail($index, 'item_id is required for this operation.');
        }
        $item = Item::where('id', $id)->where('organization_id', $orgId)->first();
        if (! $item) {
            $this->fail($index, 'Item not found in this organization.');
        }

        return $item;
    }

    private function resolveTag(string $orgId, string $userId, array $op, int $index): Tag
    {
        if (! empty($op['tag_id'])) {
            $tag = Tag::where('id', $op['tag_id'])
                ->where('organization_id', $orgId)->first();
            if (! $tag) {
                $this->fail($index, 'Tag not found in this organization.');
            }

            return $tag;
        }

        $name = trim((string) ($op['name'] ?? $op['tag_name'] ?? ''));
        if ($name === '') {
            $this->fail($index, 'tag_id or name is required for a tag operation.');
        }

        return Tag::firstOrCreate(
            ['organization_id' => $orgId, 'slug' => Str::slug($name) ?: Str::lower($name)],
            ['created_by' => $userId, 'name' => $name, 'color' => $op['color'] ?? '#6366f1'],
        );
    }

    private function result(int $index, string $action, Item $item): array
    {
        return [
            'index' => $index,
            'action' => $action,
            'id' => $item->id,
            'item_id' => $item->id,
            'item' => $item->toArray(),
        ];
    }

    private function fail(int $index, string $message): never
    {
        throw ValidationException::withMessages([
            "operations.{$index}" => [$message],
        ]);
    }
}
