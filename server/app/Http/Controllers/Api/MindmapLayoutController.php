<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\ScopesToOrganization;
use App\Http\Controllers\Controller;
use App\Models\Collection;
use App\Models\Group;
use App\Models\MindmapLayout;
use App\Models\Organization;
use App\Models\Space;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MindmapLayoutController extends Controller
{
    use ScopesToOrganization;

    /** Scope types that must exist inside the active organization. */
    private array $scopeClasses = [
        'space' => Space::class,
        'collection' => Collection::class,
        'group' => Group::class,
    ];

    public function show(Request $request): JsonResponse
    {
        [$org, $scopeType, $scopeId] = $this->resolveScope($request, $request->query());

        $record = MindmapLayout::where('organization_id', $org->id)
            ->where('scope_type', $scopeType)
            ->where('scope_id', $scopeId)
            ->first();

        return response()->json(['data' => [
            'scope_type' => $scopeType,
            'scope_id' => $scopeId,
            'layout' => $record?->layout,
        ]]);
    }

    public function update(Request $request): JsonResponse
    {
        $data = $request->validate([
            'scope_type' => ['required', 'in:organization,space,collection,group'],
            'scope_id' => ['required', 'uuid'],
            'layout' => ['required', 'array'],
        ]);
        [$org, $scopeType, $scopeId] = $this->resolveScope($request, $data);

        $record = MindmapLayout::updateOrCreate(
            [
                'organization_id' => $org->id,
                'scope_type' => $scopeType,
                'scope_id' => $scopeId,
            ],
            ['layout' => $data['layout']],
        );

        return response()->json(['data' => [
            'id' => $record->id,
            'organization_id' => $record->organization_id,
            'scope_type' => $record->scope_type,
            'scope_id' => $record->scope_id,
            'layout' => $record->layout,
            'created_at' => $record->created_at,
            'updated_at' => $record->updated_at,
        ]]);
    }

    /** @return array{0: Organization, 1: string, 2: string} */
    private function resolveScope(Request $request, array $input): array
    {
        $org = $this->activeOrganization($request);
        $scopeType = $input['scope_type'] ?? null;
        $scopeId = $input['scope_id'] ?? null;
        abort_if(! $scopeType || ! $scopeId, 422, 'scope_type and scope_id are required.');
        abort_if(
            ! in_array($scopeType, ['organization', 'space', 'collection', 'group'], true),
            422,
            'scope_type must be one of organization, space, collection, group.',
        );

        if ($scopeType === 'organization') {
            abort_if($scopeId !== $org->id, 404, 'Scope not found in this organization.');
        } else {
            $class = $this->scopeClasses[$scopeType];
            $exists = $class::where('id', $scopeId)
                ->where('organization_id', $org->id)->exists();
            abort_if(! $exists, 404, 'Scope not found in this organization.');
        }

        return [$org, $scopeType, $scopeId];
    }
}
