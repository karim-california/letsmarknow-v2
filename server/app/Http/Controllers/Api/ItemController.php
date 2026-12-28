<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\ScopesToOrganization;
use App\Http\Controllers\Controller;
use App\Models\Collection;
use App\Models\Group;
use App\Models\Item;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ItemController extends Controller
{
    use ScopesToOrganization;

    public function index(Request $request): JsonResponse
    {
        $org = $this->activeOrganization($request);
        $query = Item::where('organization_id', $org->id)->orderBy('position');
        foreach (['collection_id', 'group_id', 'space_id'] as $field) {
            if ($request->query($field)) {
                $query->where($field, $request->query($field));
            }
        }
        if ($request->has('is_starred')) {
            $query->where('is_starred', filter_var($request->query('is_starred'), FILTER_VALIDATE_BOOLEAN));
        }
        if ($request->query('q')) {
            $q = '%'.$request->query('q').'%';
            $query->where(fn ($w) => $w->where('title', 'like', $q)->orWhere('url', 'like', $q));
        }
        return response()->json(['data' => $query->get()]);
    }

    public function store(Request $request): JsonResponse
    {
        $org = $this->activeOrganization($request);
        $data = $request->validate([
            'collection_id' => ['nullable', 'uuid'],
            'group_id' => ['nullable', 'uuid'],
            'url' => ['required', 'url', 'max:2048'],
            'title' => ['nullable', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'favicon_url' => ['nullable', 'string', 'max:2048'],
            'color' => ['nullable', 'string', 'max:32'],
            'source' => ['nullable', 'string', 'max:64'],
            'position' => ['nullable', 'integer', 'min:0'],
        ]);
        abort_if(empty($data['collection_id']) && empty($data['group_id']), 422, 'collection_id or group_id is required.');

        $collection = null;
        $group = null;
        if (! empty($data['group_id'])) {
            $group = Group::where('id', $data['group_id'])->where('organization_id', $org->id)->first();
            abort_if(! $group, 404, 'Group not found.');
            $collection = $group->collection;
        }
        if (! empty($data['collection_id'])) {
            $collection = Collection::where('id', $data['collection_id'])
                ->where('organization_id', $org->id)->first();
            abort_if(! $collection, 404, 'Collection not found.');
        }

        $item = Item::create([
            'organization_id' => $org->id,
            'space_id' => $collection?->space_id,
            'collection_id' => $collection?->id,
            'group_id' => $group?->id,
            'title' => $data['title'] ?? $data['url'],
            'url' => $data['url'],
            'domain' => parse_url($data['url'], PHP_URL_HOST) ?: '',
            'description' => $data['description'] ?? null,
            'favicon_url' => $data['favicon_url'] ?? null,
            'color' => $data['color'] ?? '#6366f1',
            'source' => $data['source'] ?? 'manual',
            'position' => $data['position'] ?? Item::where('collection_id', $collection?->id)->count(),
        ]);
        return response()->json(['data' => $item], 201);
    }

    public function show(Request $request, string $item): JsonResponse
    {
        return response()->json(['data' => $this->find($request, $item)]);
    }

    public function update(Request $request, string $item): JsonResponse
    {
        $model = $this->find($request, $item);
        $data = $request->validate([
            'title' => ['sometimes', 'string', 'max:255'],
            'url' => ['sometimes', 'url', 'max:2048'],
            'description' => ['nullable', 'string'],
            'favicon_url' => ['nullable', 'string', 'max:2048'],
            'color' => ['nullable', 'string', 'max:32'],
            'is_starred' => ['nullable', 'boolean'],
            'position' => ['nullable', 'integer', 'min:0'],
        ]);
        if (isset($data['url'])) {
            $data['domain'] = parse_url($data['url'], PHP_URL_HOST) ?: '';
        }
        $model->update(array_filter($data, fn ($v) => $v !== null));
        return response()->json(['data' => $model->fresh()]);
    }

    public function destroy(Request $request, string $item): JsonResponse
    {
        $this->find($request, $item)->delete();
        return response()->json(['data' => ['deleted' => true]]);
    }

    private function find(Request $request, string $id): Item
    {
        $item = Item::find($id);
        abort_if(! $item, 404, 'Item not found.');
        $this->assertMember($request, $item->organization_id);
        return $item;
    }
}
