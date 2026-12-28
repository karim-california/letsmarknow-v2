<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\ScopesToOrganization;
use App\Http\Controllers\Controller;
use App\Models\Item;
use App\Models\NextItem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class NextItemController extends Controller
{
    use ScopesToOrganization;

    public function index(Request $request): JsonResponse
    {
        $org = $this->activeOrganization($request);
        $query = NextItem::where('organization_id', $org->id)
            ->orderBy('position')->orderBy('created_at');
        if ($request->has('completed')) {
            $completed = filter_var($request->query('completed'), FILTER_VALIDATE_BOOLEAN);
            $completed ? $query->whereNotNull('completed_at') : $query->whereNull('completed_at');
        }

        return response()->json(['data' => $query->get()]);
    }

    public function store(Request $request): JsonResponse
    {
        $org = $this->activeOrganization($request);
        $data = $request->validate([
            'item_id' => ['nullable', 'uuid'],
            'title' => ['nullable', 'string', 'max:255'],
            'url' => ['nullable', 'string', 'max:2048'],
            'note' => ['nullable', 'string'],
            'position' => ['nullable', 'integer', 'min:0'],
            'completed_at' => ['nullable', 'date'],
        ]);

        $item = null;
        if (! empty($data['item_id'])) {
            $item = Item::where('id', $data['item_id'])
                ->where('organization_id', $org->id)->first();
            abort_if(! $item, 404, 'Item not found.');
        }
        $title = $data['title'] ?? $item?->title;
        abort_if(! $title, 422, 'title is required when item_id is not given.');

        $next = NextItem::create([
            'organization_id' => $org->id,
            'user_id' => $request->user()->id,
            'item_id' => $item?->id,
            'title' => $title,
            'url' => $data['url'] ?? $item?->url,
            'note' => $data['note'] ?? null,
            'position' => $data['position'] ?? NextItem::where('organization_id', $org->id)->count(),
            'completed_at' => $data['completed_at'] ?? null,
        ]);

        return response()->json(['data' => $next], 201);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        return response()->json(['data' => $this->find($request, $id)]);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $next = $this->find($request, $id);
        $data = $request->validate([
            'item_id' => ['sometimes', 'nullable', 'uuid'],
            'title' => ['sometimes', 'string', 'max:255'],
            'url' => ['sometimes', 'nullable', 'string', 'max:2048'],
            'note' => ['sometimes', 'nullable', 'string'],
            'position' => ['sometimes', 'integer', 'min:0'],
            'completed_at' => ['sometimes', 'nullable', 'date'],
        ]);

        if (array_key_exists('item_id', $data) && $data['item_id']) {
            $item = Item::where('id', $data['item_id'])
                ->where('organization_id', $next->organization_id)->first();
            abort_if(! $item, 404, 'Item not found.');
        }

        // Only touch keys the client actually sent, so completed_at can be cleared with null.
        $next->update(array_intersect_key($data, $request->all()));

        return response()->json(['data' => $next->fresh()]);
    }

    public function destroy(Request $request, string $id): JsonResponse
    {
        $this->find($request, $id)->delete();

        return response()->json(['data' => ['deleted' => true]]);
    }

    public function complete(Request $request, string $id): JsonResponse
    {
        $next = $this->find($request, $id);
        if (! $next->completed_at) {
            $next->update(['completed_at' => now()]);
        }

        return response()->json(['data' => $next->fresh()]);
    }

    public function clearCompleted(Request $request): JsonResponse
    {
        $org = $this->activeOrganization($request);
        $completed = NextItem::where('organization_id', $org->id)
            ->whereNotNull('completed_at')->get();
        foreach ($completed as $next) {
            $next->delete();
        }

        return response()->json(['data' => [
            'cleared_count' => $completed->count(),
            'deleted_count' => $completed->count(),
        ]]);
    }

    public function reorder(Request $request): JsonResponse
    {
        $org = $this->activeOrganization($request);
        $data = $request->validate([
            'ids' => ['required', 'array'],
            'ids.*' => ['uuid'],
        ]);

        $ids = array_values(array_unique($data['ids']));
        $items = NextItem::where('organization_id', $org->id)
            ->whereIn('id', $ids)->get()->keyBy('id');
        abort_if($items->count() !== count($ids), 404, 'One or more next items were not found.');

        DB::transaction(function () use ($ids, $items) {
            foreach ($ids as $position => $id) {
                $items[$id]->update(['position' => $position]);
            }
        });

        return response()->json(['data' => NextItem::where('organization_id', $org->id)
            ->orderBy('position')->orderBy('created_at')->get()]);
    }

    public function poll(Request $request): JsonResponse
    {
        $org = $this->activeOrganization($request);
        $data = $request->validate([
            'updated_since' => ['required', 'date'],
        ]);
        $since = Carbon::parse($data['updated_since']);

        $changed = NextItem::withTrashed()
            ->where('organization_id', $org->id)
            ->where('updated_at', '>', $since)
            ->orderBy('updated_at')
            ->get();

        return response()->json(['data' => [
            'changed' => $changed,
            'server_time' => now()->toIso8601String(),
        ]]);
    }

    private function find(Request $request, string $id): NextItem
    {
        $next = NextItem::find($id);
        abort_if(! $next, 404, 'Next item not found.');
        $this->assertMember($request, $next->organization_id);

        return $next;
    }
}
