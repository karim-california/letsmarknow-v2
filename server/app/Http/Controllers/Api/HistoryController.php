<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\ScopesToOrganization;
use App\Http\Controllers\Controller;
use App\Models\Collection;
use App\Models\Group;
use App\Models\HistoryEvent;
use App\Models\Item;
use App\Models\Space;
use App\Services\HistoryRecorder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class HistoryController extends Controller
{
    use ScopesToOrganization;

    /** @var array<string, class-string<Model>> */
    private array $entityClasses = [
        'item' => Item::class,
        'collection' => Collection::class,
        'group' => Group::class,
        'space' => Space::class,
    ];

    public function index(Request $request): JsonResponse
    {
        $org = $this->activeOrganization($request);
        $data = $request->validate([
            'entity_type' => ['nullable', 'in:item,collection,group,space'],
            'entity_id' => ['nullable', 'uuid'],
            'action' => ['nullable', 'in:created,updated,deleted,restored'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:200'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        $query = HistoryEvent::where('organization_id', $org->id)
            ->orderByDesc('created_at')
            ->orderByDesc('updated_at');
        if (! empty($data['entity_type'])) {
            $query->where('entity_type', $data['entity_type']);
        }
        if (! empty($data['entity_id'])) {
            $query->where('entity_id', $data['entity_id']);
        }
        if (! empty($data['action'])) {
            $query->where('action', $data['action']);
        }

        $paginator = $query->paginate($data['limit'] ?? 50);

        return response()->json([
            'data' => $paginator->items(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
        ]);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        return response()->json(['data' => $this->payload($this->find($request, $id))]);
    }

    public function undo(Request $request, string $id): JsonResponse
    {
        $event = $this->find($request, $id);
        abort_if($event->undone_at !== null, 422, 'This history event has already been undone.');

        $entity = $this->entity($event);
        abort_if(! $entity, 422, 'The entity for this history event no longer exists.');

        DB::transaction(function () use ($event, $entity) {
            HistoryRecorder::withoutRecording(function () use ($event, $entity) {
                match ($event->action) {
                    // Undoing a creation removes the entity; undoing a deletion brings it back.
                    'created', 'restored' => $entity->trashed() ?: $entity->delete(),
                    'deleted' => $entity->trashed() ? $entity->restore() : null,
                    'updated' => $this->applyFields($entity, $event->before),
                    default => abort(422, 'This history action cannot be undone.'),
                };
            });
            $event->update(['undone_at' => now()]);
        });

        return response()->json(['data' => $this->payload($event->fresh())]);
    }

    public function redo(Request $request, string $id): JsonResponse
    {
        $event = $this->find($request, $id);
        abort_if($event->undone_at === null, 422, 'This history event has not been undone.');

        $entity = $this->entity($event);
        abort_if(! $entity, 422, 'The entity for this history event no longer exists.');

        DB::transaction(function () use ($event, $entity) {
            HistoryRecorder::withoutRecording(function () use ($event, $entity) {
                match ($event->action) {
                    'created', 'restored' => $entity->trashed() ? $entity->restore() : null,
                    'deleted' => $entity->trashed() ?: $entity->delete(),
                    'updated' => $this->applyFields($entity, $event->after),
                    default => abort(422, 'This history action cannot be redone.'),
                };
            });
            $event->update(['undone_at' => null]);
        });

        return response()->json(['data' => $this->payload($event->fresh())]);
    }

    private function find(Request $request, string $id): HistoryEvent
    {
        $event = HistoryEvent::find($id);
        abort_if(! $event, 404, 'History event not found.');
        $this->assertMember($request, $event->organization_id);

        return $event;
    }

    private function entity(HistoryEvent $event): ?Model
    {
        $class = $this->entityClasses[$event->entity_type] ?? null;
        if (! $class) {
            return null;
        }

        return $class::withTrashed()
            ->where('id', $event->entity_id)
            ->where('organization_id', $event->organization_id)
            ->first();
    }

    /** Apply only fillable fields from a before/after snapshot. */
    private function applyFields(Model $entity, ?array $snapshot): void
    {
        $fields = array_intersect_key($snapshot ?? [], array_flip($entity->getFillable()));
        // Never let a snapshot move an entity between organizations.
        unset($fields['organization_id']);
        if ($fields) {
            $entity->forceFill($fields)->save();
        }
    }

    private function payload(HistoryEvent $event): array
    {
        $entity = $this->entity($event);

        return array_merge($event->toArray(), [
            'entity' => $entity?->toArray(),
        ]);
    }
}
