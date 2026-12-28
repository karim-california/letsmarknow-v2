<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\ScopesToOrganization;
use App\Http\Controllers\Controller;
use App\Models\Collection;
use App\Models\Group;
use App\Models\Item;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SessionSaveController extends Controller
{
    use ScopesToOrganization;

    private array $internalPrefixes = ['chrome://', 'about:', 'chrome-extension://'];

    public function store(Request $request): JsonResponse
    {
        [$org, $collection, $group, $tabs, $dedupe] = $this->prepare($request);
        [$toCreate, $skipped] = $this->plan($collection, $group, $tabs, $dedupe);

        $created = DB::transaction(function () use ($org, $collection, $group, $toCreate) {
            $position = Item::where('collection_id', $collection?->id)->count();
            $created = [];
            foreach ($toCreate as $tab) {
                $created[] = Item::create([
                    'organization_id' => $org->id,
                    'space_id' => $collection?->space_id,
                    'collection_id' => $collection?->id,
                    'group_id' => $group?->id,
                    'title' => $tab['title'] ?? $tab['url'],
                    'url' => $tab['url'],
                    'domain' => parse_url($tab['url'], PHP_URL_HOST) ?: '',
                    'favicon_url' => $tab['favicon_url'] ?? null,
                    'source' => 'session',
                    'position' => $position++,
                ]);
            }

            return $created;
        });

        return response()->json(['data' => [
            'items' => $created,
            'created' => $created,
            'created_count' => count($created),
            'skipped_count' => count($skipped),
            'skipped' => $skipped,
        ]], 201);
    }

    public function preview(Request $request): JsonResponse
    {
        [, $collection, $group, $tabs, $dedupe] = $this->prepare($request);
        [$toCreate, $skipped] = $this->plan($collection, $group, $tabs, $dedupe);

        return response()->json(['data' => [
            'would_create' => count($toCreate),
            'would_create_count' => count($toCreate),
            'skipped' => count($skipped),
            'skipped_count' => count($skipped),
            'items' => $toCreate,
            'skipped_items' => $skipped,
        ]]);
    }

    /** @return array{0: mixed, 1: ?Collection, 2: ?Group, 3: array, 4: bool} */
    private function prepare(Request $request): array
    {
        $org = $this->activeOrganization($request);
        $data = $request->validate([
            'collection_id' => ['nullable', 'uuid'],
            'group_id' => ['nullable', 'uuid'],
            'tabs' => ['required', 'array'],
            'tabs.*.title' => ['nullable', 'string', 'max:255'],
            'tabs.*.url' => ['required', 'string', 'max:2048'],
            'tabs.*.favicon_url' => ['nullable', 'string', 'max:2048'],
            'dedupe' => ['nullable', 'boolean'],
        ]);
        abort_if(empty($data['collection_id']) && empty($data['group_id']), 422, 'collection_id or group_id is required.');

        $collection = null;
        $group = null;
        if (! empty($data['group_id'])) {
            $group = Group::where('id', $data['group_id'])
                ->where('organization_id', $org->id)->first();
            abort_if(! $group, 404, 'Group not found.');
            $collection = $group->collection;
        }
        if (! empty($data['collection_id'])) {
            $collection = Collection::where('id', $data['collection_id'])
                ->where('organization_id', $org->id)->first();
            abort_if(! $collection, 404, 'Collection not found.');
            abort_if($group && $group->collection_id !== $collection->id, 422, 'Group does not belong to the given collection.');
        }

        return [$org, $collection, $group, $data['tabs'], $data['dedupe'] ?? true];
    }

    /** Split tabs into [toCreate, skipped] without writing anything. */
    private function plan(?Collection $collection, ?Group $group, array $tabs, bool $dedupe): array
    {
        $existing = [];
        if ($dedupe) {
            $query = $group
                ? Item::where('group_id', $group->id)
                : Item::where('collection_id', $collection?->id);
            $existing = $query->pluck('url')->map(fn ($u) => trim($u))->all();
        }

        $toCreate = [];
        $skipped = [];
        $seen = $existing;
        foreach ($tabs as $tab) {
            $url = trim($tab['url']);
            $tab['url'] = $url;
            if ($this->isInternal($url)) {
                $skipped[] = array_merge($tab, ['reason' => 'internal_url']);
                continue;
            }
            if ($dedupe && in_array($url, $seen, true)) {
                $skipped[] = array_merge($tab, ['reason' => 'duplicate']);
                continue;
            }
            $seen[] = $url;
            $toCreate[] = $tab;
        }

        return [$toCreate, $skipped];
    }

    private function isInternal(string $url): bool
    {
        $lower = strtolower($url);
        foreach ($this->internalPrefixes as $prefix) {
            if (str_starts_with($lower, $prefix)) {
                return true;
            }
        }

        return false;
    }
}
