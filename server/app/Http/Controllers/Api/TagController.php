<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\ScopesToOrganization;
use App\Http\Controllers\Controller;
use App\Models\Item;
use App\Models\Tag;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class TagController extends Controller
{
    use ScopesToOrganization;

    public function index(Request $request): JsonResponse
    {
        $org = $this->activeOrganization($request);

        return response()->json(['data' => Tag::where('organization_id', $org->id)
            ->orderBy('name')->get()]);
    }

    public function store(Request $request): JsonResponse
    {
        $org = $this->activeOrganization($request);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'color' => ['nullable', 'string', 'max:32'],
        ]);
        $slug = $this->slug($data['name']);
        abort_if(
            Tag::where('organization_id', $org->id)->where('slug', $slug)->exists(),
            422,
            'A tag with this name already exists in this organization.',
        );

        $tag = Tag::create([
            'organization_id' => $org->id,
            'created_by' => $request->user()->id,
            'name' => trim($data['name']),
            'slug' => $slug,
            'color' => $data['color'] ?? '#6366f1',
            'usage_count' => 0,
        ]);

        return response()->json(['data' => $tag], 201);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        return response()->json(['data' => $this->find($request, $id)]);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $tag = $this->find($request, $id);
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:255'],
            'color' => ['sometimes', 'nullable', 'string', 'max:32'],
        ]);

        if (isset($data['name'])) {
            $slug = $this->slug($data['name']);
            abort_if(
                Tag::where('organization_id', $tag->organization_id)
                    ->where('slug', $slug)->whereKeyNot($tag->id)->exists(),
                422,
                'A tag with this name already exists in this organization.',
            );
            $data['name'] = trim($data['name']);
            $data['slug'] = $slug;
        }
        $tag->update(array_filter($data, fn ($v) => $v !== null));

        return response()->json(['data' => $tag->fresh()]);
    }

    public function destroy(Request $request, string $id): JsonResponse
    {
        $this->find($request, $id)->delete();

        return response()->json(['data' => ['deleted' => true]]);
    }

    /** POST v1/items/{id}/tags {tag_id|name} — attach, creating the tag by name if needed. */
    public function attach(Request $request, string $id): JsonResponse
    {
        $item = $this->findItem($request, $id);
        $data = $request->validate([
            'tag_id' => ['nullable', 'uuid'],
            'name' => ['nullable', 'string', 'max:255'],
            'color' => ['nullable', 'string', 'max:32'],
        ]);
        abort_if(empty($data['tag_id']) && empty($data['name']), 422, 'tag_id or name is required.');

        if (! empty($data['tag_id'])) {
            $tag = Tag::where('id', $data['tag_id'])
                ->where('organization_id', $item->organization_id)->first();
            abort_if(! $tag, 404, 'Tag not found.');
        } else {
            $tag = Tag::firstOrCreate(
                ['organization_id' => $item->organization_id, 'slug' => $this->slug($data['name'])],
                [
                    'created_by' => $request->user()->id,
                    'name' => trim($data['name']),
                    'color' => $data['color'] ?? '#6366f1',
                ],
            );
        }

        $attached = $item->tags()->syncWithoutDetaching([$tag->id])['attached'] !== [];
        $tag->update(['usage_count' => $tag->items()->count()]);

        return response()->json(['data' => $tag->fresh()], $attached ? 201 : 200);
    }

    /** DELETE v1/items/{id}/tags/{tagId} — detach (idempotent). */
    public function detach(Request $request, string $id, string $tagId): JsonResponse
    {
        $item = $this->findItem($request, $id);
        $tag = Tag::where('id', $tagId)
            ->where('organization_id', $item->organization_id)->first();
        abort_if(! $tag, 404, 'Tag not found.');

        $detached = $item->tags()->detach($tag->id) > 0;
        $tag->update(['usage_count' => $tag->items()->count()]);

        return response()->json(['data' => [
            'detached' => $detached,
            'tag' => $tag->fresh(),
        ]]);
    }

    private function find(Request $request, string $id): Tag
    {
        $tag = Tag::find($id);
        abort_if(! $tag, 404, 'Tag not found.');
        $this->assertMember($request, $tag->organization_id);

        return $tag;
    }

    private function findItem(Request $request, string $id): Item
    {
        $item = Item::find($id);
        abort_if(! $item, 404, 'Item not found.');
        $this->assertMember($request, $item->organization_id);

        return $item;
    }

    private function slug(string $name): string
    {
        return Str::slug(trim($name)) ?: Str::lower(trim($name));
    }
}
