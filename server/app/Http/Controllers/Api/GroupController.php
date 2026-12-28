<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\ScopesToOrganization;
use App\Http\Controllers\Controller;
use App\Models\Collection;
use App\Models\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class GroupController extends Controller
{
    use ScopesToOrganization;

    public function index(Request $request): JsonResponse
    {
        $org = $this->activeOrganization($request);
        $query = Group::where('organization_id', $org->id)->withCount('items')->orderBy('position');
        if ($request->query('collection_id')) {
            $query->where('collection_id', $request->query('collection_id'));
        }
        $groups = $query->get()->map(fn ($g) => array_merge($g->toArray(), [
            'item_count_cache' => $g->items_count,
        ]));
        return response()->json(['data' => $groups]);
    }

    public function store(Request $request): JsonResponse
    {
        $org = $this->activeOrganization($request);
        $data = $request->validate([
            'collection_id' => ['required', 'uuid'],
            'name' => ['required', 'string', 'max:255'],
            'color' => ['nullable', 'string', 'max:32'],
            'position' => ['nullable', 'integer', 'min:0'],
        ]);
        $collection = Collection::where('id', $data['collection_id'])
            ->where('organization_id', $org->id)->first();
        abort_if(! $collection, 404, 'Collection not found.');

        $group = Group::create([
            'organization_id' => $org->id,
            'space_id' => $collection->space_id,
            'collection_id' => $collection->id,
            'name' => $data['name'],
            'color' => $data['color'] ?? '#6366f1',
            'position' => $data['position'] ?? Group::where('collection_id', $collection->id)->count(),
        ]);
        return response()->json(['data' => array_merge($group->toArray(), ['item_count_cache' => 0])], 201);
    }

    public function show(Request $request, string $group): JsonResponse
    {
        return response()->json(['data' => $this->find($request, $group)]);
    }

    public function update(Request $request, string $group): JsonResponse
    {
        $model = $this->find($request, $group);
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:255'],
            'color' => ['nullable', 'string', 'max:32'],
            'is_starred' => ['nullable', 'boolean'],
            'is_hidden' => ['nullable', 'boolean'],
            'position' => ['nullable', 'integer', 'min:0'],
        ]);
        $model->update(array_filter($data, fn ($v) => $v !== null));
        return response()->json(['data' => $model->fresh()]);
    }

    public function destroy(Request $request, string $group): JsonResponse
    {
        $this->find($request, $group)->delete();
        return response()->json(['data' => ['deleted' => true]]);
    }

    private function find(Request $request, string $id): Group
    {
        $group = Group::find($id);
        abort_if(! $group, 404, 'Group not found.');
        $this->assertMember($request, $group->organization_id);
        return $group;
    }
}
