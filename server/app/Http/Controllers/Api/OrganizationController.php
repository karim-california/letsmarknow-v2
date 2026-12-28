<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\ScopesToOrganization;
use App\Http\Controllers\Controller;
use App\Models\Organization;
use App\Models\OrganizationMember;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class OrganizationController extends Controller
{
    use ScopesToOrganization;

    public function index(Request $request): JsonResponse
    {
        return response()->json(['data' => $request->user()->organizations()->get()]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
        ]);
        $base = Str::slug($data['name']) ?: 'workspace';
        $slug = $base; $i = 2;
        while (Organization::withTrashed()->where('slug', $slug)->exists()) {
            $slug = $base.'-'.$i++;
        }
        $org = Organization::create($data + ['owner_id' => $request->user()->id, 'slug' => $slug]);
        OrganizationMember::create(['organization_id' => $org->id, 'user_id' => $request->user()->id, 'role' => 'owner']);
        return response()->json(['data' => $org], 201);
    }

    public function show(Request $request, string $organization): JsonResponse
    {
        $org = $this->findMemberOrg($request, $organization);
        return response()->json(['data' => $org]);
    }

    public function update(Request $request, string $organization): JsonResponse
    {
        $org = $this->findMemberOrg($request, $organization);
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
        ]);
        $org->update($data);
        return response()->json(['data' => $org->fresh()]);
    }

    public function destroy(Request $request, string $organization): JsonResponse
    {
        $org = $this->findMemberOrg($request, $organization);
        abort_if($org->owner_id !== $request->user()->id, 403, 'Only the owner can delete this organization.');
        $org->delete();
        return response()->json(['data' => ['deleted' => true]]);
    }

    private function findMemberOrg(Request $request, string $id): Organization
    {
        $org = $request->user()->organizations()->where('organizations.id', $id)->first();
        abort_if(! $org, 404, 'Organization not found.');
        return $org;
    }
}
