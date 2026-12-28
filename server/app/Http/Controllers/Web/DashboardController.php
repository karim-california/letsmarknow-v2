<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Collection;
use App\Models\Group;
use App\Models\Item;
use App\Models\Space;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

class DashboardController extends Controller
{
    public function index(Request $request): Response
    {
        $q = trim((string) $request->query('q', ''));
        $filterItems = function ($query) use ($q) {
            if ($q !== '') {
                $like = '%'.addcslashes($q, '%_\\').'%';
                $query->where(fn ($w) => $w->where('title', 'like', $like)->orWhere('url', 'like', $like));
            }
        };

        $org = $request->user()->organizations()
            ->with([
                'spaces.collections.groups.items' => $filterItems,
                'spaces.collections.items' => $filterItems,
            ])
            ->first();

        return Inertia::render('Dashboard', [
            'organization' => $org,
            'spaces' => $org?->spaces ?? [],
            'q' => $q,
        ]);
    }

    public function storeSpace(Request $request): RedirectResponse
    {
        $org = $this->org($request);
        $data = $request->validate(['name' => ['required', 'string', 'max:255']]);
        Space::create([
            'organization_id' => $org->id,
            'name' => $data['name'],
            'slug' => Str::slug($data['name']) ?: 'space',
            'position' => Space::where('organization_id', $org->id)->count(),
        ]);
        return back()->with('success', 'Space created.');
    }

    public function storeCollection(Request $request): RedirectResponse
    {
        $org = $this->org($request);
        $data = $request->validate([
            'space_id' => ['required', 'uuid'],
            'name' => ['required', 'string', 'max:255'],
        ]);
        $space = Space::where('id', $data['space_id'])->where('organization_id', $org->id)->firstOrFail();
        Collection::create([
            'organization_id' => $org->id,
            'space_id' => $space->id,
            'name' => $data['name'],
            'slug' => Str::slug($data['name']) ?: null,
            'position' => Collection::where('space_id', $space->id)->count(),
        ]);
        return back()->with('success', 'Collection created.');
    }

    public function storeGroup(Request $request): RedirectResponse
    {
        $org = $this->org($request);
        $data = $request->validate([
            'collection_id' => ['required', 'uuid'],
            'name' => ['required', 'string', 'max:255'],
        ]);
        $collection = Collection::where('id', $data['collection_id'])
            ->where('organization_id', $org->id)->firstOrFail();
        Group::create([
            'organization_id' => $org->id,
            'space_id' => $collection->space_id,
            'collection_id' => $collection->id,
            'name' => $data['name'],
            'position' => Group::where('collection_id', $collection->id)->count(),
        ]);
        return back()->with('success', 'Group created.');
    }

    public function storeItem(Request $request): RedirectResponse
    {
        $org = $this->org($request);
        $data = $request->validate([
            'collection_id' => ['required', 'uuid'],
            'group_id' => ['nullable', 'uuid'],
            'title' => ['nullable', 'string', 'max:255'],
            'url' => ['required', 'url', 'max:2048'],
        ]);
        $collection = Collection::where('id', $data['collection_id'])
            ->where('organization_id', $org->id)->firstOrFail();
        $group = null;
        if (! empty($data['group_id'])) {
            $group = Group::where('id', $data['group_id'])
                ->where('organization_id', $org->id)->firstOrFail();
        }
        Item::create([
            'organization_id' => $org->id,
            'space_id' => $collection->space_id,
            'collection_id' => $collection->id,
            'group_id' => $group?->id,
            'title' => $data['title'] ?? $data['url'],
            'url' => $data['url'],
            'domain' => parse_url($data['url'], PHP_URL_HOST) ?: '',
            'position' => Item::where('collection_id', $collection->id)->count(),
        ]);
        return back()->with('success', 'Item saved.');
    }

    private function org(Request $request)
    {
        $org = $request->user()->organizations()->first();
        abort_if(! $org, 404, 'No organization found.');
        return $org;
    }
}
