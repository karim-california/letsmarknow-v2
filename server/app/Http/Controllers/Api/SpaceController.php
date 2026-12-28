<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\ScopesToOrganization;
use App\Http\Controllers\Controller;
use App\Models\Space;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class SpaceController extends Controller
{
    use ScopesToOrganization;

    public function index(Request $request): JsonResponse
    {
        $org = $this->activeOrganization($request);
        $spaces = Space::where('organization_id', $org->id)->withCount('collections')
            ->orderBy('position')->get()
            ->map(fn ($s) => array_merge($s->toArray(), ['collection_count' => $s->collections_count]));
        return response()->json(['data' => $spaces]);
    }

    public function store(Request $request): JsonResponse
    {
        $org = $this->activeOrganization($request);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'color' => ['nullable', 'string', 'max:32'],
            'icon' => ['nullable', 'string', 'max:64'],
            'visibility' => ['nullable', 'in:private,org'],
            'position' => ['nullable', 'integer', 'min:0'],
        ]);
        $space = Space::create($data + [
            'organization_id' => $org->id,
            'slug' => Str::slug($data['name']) ?: 'space',
            'position' => $data['position'] ?? Space::where('organization_id', $org->id)->count(),
        ]);
        return response()->json(['data' => array_merge($space->toArray(), ['collection_count' => 0])], 201);
    }

    public function show(Request $request, string $space): JsonResponse
    {
        return response()->json(['data' => $this->find($request, $space)]);
    }

    public function update(Request $request, string $space): JsonResponse
    {
        $model = $this->find($request, $space);
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'color' => ['nullable', 'string', 'max:32'],
            'icon' => ['nullable', 'string', 'max:64'],
            'visibility' => ['nullable', 'in:private,org'],
            'is_starred' => ['nullable', 'boolean'],
            'position' => ['nullable', 'integer', 'min:0'],
        ]);
        $model->update(array_filter($data, fn ($v) => $v !== null));
        return response()->json(['data' => $model->fresh()]);
    }

    public function destroy(Request $request, string $space): JsonResponse
    {
        $this->find($request, $space)->delete();
        return response()->json(['data' => ['deleted' => true]]);
    }

    private function find(Request $request, string $id): Space
    {
        $space = Space::find($id);
        abort_if(! $space, 404, 'Space not found.');
        $this->assertMember($request, $space->organization_id);
        return $space;
    }
}
