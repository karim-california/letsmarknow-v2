<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\ScopesToOrganization;
use App\Http\Controllers\Controller;
use App\Models\Collection;
use App\Models\Group;
use App\Models\Item;
use App\Models\Space;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class TrashController extends Controller
{
    use ScopesToOrganization;

    /** Plural group key => model class. */
    private array $types = [
        'items' => Item::class,
        'collections' => Collection::class,
        'groups' => Group::class,
        'spaces' => Space::class,
    ];

    public function index(Request $request): JsonResponse
    {
        $org = $this->activeOrganization($request);
        $data = [];
        foreach ($this->types as $key => $class) {
            $data[$key] = $class::onlyTrashed()
                ->where('organization_id', $org->id)
                ->orderByDesc('deleted_at')
                ->get();
        }

        return response()->json(['data' => $data]);
    }

    public function restore(Request $request, string $type, string $id): JsonResponse
    {
        $entity = $this->findTrashed($request, $type, $id);
        $entity->restore();

        return response()->json(['data' => $entity->fresh()]);
    }

    public function destroy(Request $request, string $type, string $id): JsonResponse
    {
        $entity = $this->findTrashed($request, $type, $id);
        $entity->forceDelete();

        return response()->json(['data' => ['deleted' => true, 'purged' => true, 'id' => $id]]);
    }

    public function empty(Request $request): JsonResponse
    {
        $org = $this->activeOrganization($request);

        $purged = DB::transaction(function () use ($org) {
            $count = 0;
            // Children first so FK cascades do not remove rows before they are counted/purged.
            foreach (['items', 'groups', 'collections', 'spaces'] as $key) {
                $class = $this->types[$key];
                $trashed = $class::onlyTrashed()->where('organization_id', $org->id)->get();
                $count += $trashed->count();
                foreach ($trashed as $entity) {
                    // A parent purge may already have cascade-deleted this row.
                    if ($class::onlyTrashed()->whereKey($entity->id)->exists()) {
                        $entity->forceDelete();
                    }
                }
            }

            return $count;
        });

        return response()->json(['data' => ['purged_count' => $purged]]);
    }

    private function findTrashed(Request $request, string $type, string $id): Model
    {
        $key = $this->normalizeType($type);
        abort_if(! $key, 404, 'Trash type not found.');
        $class = $this->types[$key];

        $entity = $class::onlyTrashed()->find($id);
        abort_if(! $entity, 404, 'Trashed entity not found.');
        $this->assertMember($request, $entity->organization_id);

        return $entity;
    }

    private function normalizeType(string $type): ?string
    {
        $type = strtolower($type);
        if (isset($this->types[$type])) {
            return $type;
        }
        $plural = $type.'s';

        return isset($this->types[$plural]) ? $plural : null;
    }
}
