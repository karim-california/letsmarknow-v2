<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\ScopesToOrganization;
use App\Http\Controllers\Controller;
use App\Models\Collection;
use App\Models\Space;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class CollectionController extends Controller
{
    use ScopesToOrganization;

    public function index(Request $request): JsonResponse
    {
        $org = $this->activeOrganization($request);
        $query = Collection::where('organization_id', $org->id)
            ->withCount(['items', 'groups'])->orderBy('position');
        if ($request->query('space_id')) {
            $query->where('space_id', $request->query('space_id'));
        }
        $collections = $query->get()->map(fn ($c) => array_merge($c->toArray(), [
            'item_count_cache' => $c->items_count,
            'group_count_cache' => $c->groups_count,
        ]));
        return response()->json(['data' => $collections]);
    }

    public function store(Request $request): JsonResponse
    {
        $org = $this->activeOrganization($request);
        $data = $request->validate([
            'space_id' => ['required', 'uuid'],
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'color' => ['nullable', 'string', 'max:32'],
            'view_mode' => ['nullable', 'in:list,grid,compact,mindmap,column'],
            'default_view_mode' => ['nullable', 'in:list,grid,compact,mindmap,column'],
            'position' => ['nullable', 'integer', 'min:0'],
        ]);
        $space = Space::where('id', $data['space_id'])->where('organization_id', $org->id)->first();
        abort_if(! $space, 404, 'Space not found.');

        $collection = Collection::create([
            'organization_id' => $org->id,
            'space_id' => $space->id,
            'name' => $data['name'],
            'slug' => Str::slug($data['name']) ?: null,
            'description' => $data['description'] ?? null,
            'color' => $data['color'] ?? '#6366f1',
            'default_view_mode' => $data['default_view_mode'] ?? $data['view_mode'] ?? 'list',
            'position' => $data['position'] ?? Collection::where('space_id', $space->id)->count(),
        ]);
        return response()->json(['data' => array_merge($collection->toArray(), [
            'item_count_cache' => 0, 'group_count_cache' => 0,
        ])], 201);
    }

    public function show(Request $request, string $collection): JsonResponse
    {
        return response()->json(['data' => $this->find($request, $collection)]);
    }

    public function update(Request $request, string $collection): JsonResponse
    {
        $model = $this->find($request, $collection);
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'color' => ['nullable', 'string', 'max:32'],
            'is_starred' => ['nullable', 'boolean'],
            'view_mode' => ['nullable', 'in:list,grid,compact,mindmap,column'],
            'default_view_mode' => ['nullable', 'in:list,grid,compact,mindmap,column'],
            'position' => ['nullable', 'integer', 'min:0'],
        ]);
        if (isset($data['view_mode'])) {
            $data['default_view_mode'] = $data['view_mode'];
            unset($data['view_mode']);
        }
        $model->update(array_filter($data, fn ($v) => $v !== null));
        return response()->json(['data' => $model->fresh()]);
    }

    public function destroy(Request $request, string $collection): JsonResponse
    {
        $this->find($request, $collection)->delete();
        return response()->json(['data' => ['deleted' => true]]);
    }

    private function find(Request $request, string $id): Collection
    {
        $collection = Collection::find($id);
        abort_if(! $collection, 404, 'Collection not found.');
        $this->assertMember($request, $collection->organization_id);
        return $collection;
    }
}
