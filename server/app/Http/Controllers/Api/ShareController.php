<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\ScopesToOrganization;
use App\Http\Controllers\Controller;
use App\Models\Organization;
use App\Models\ShareLink;
use App\Support\ShareContents;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ShareController extends Controller
{
    use ScopesToOrganization;

    public function index(Request $request): JsonResponse
    {
        $org = $this->activeOrganization($request);
        $shares = ShareLink::where('organization_id', $org->id)
            ->when($request->filled('target_type'), fn ($q) => $q->where('target_type', $request->input('target_type')))
            ->when($request->filled('target_id'), fn ($q) => $q->where('target_id', $request->input('target_id')))
            ->latest()->get()
            ->map(fn (ShareLink $s) => ShareContents::resource($s));

        return response()->json(['data' => $shares]);
    }

    public function store(Request $request): JsonResponse
    {
        $org = $this->activeOrganization($request);
        $data = $this->validateShare($request, checkSlugUnique: true);
        $target = $this->assertTargetInOrg($data['target_type'], $data['target_id'], $org);

        $share = ShareLink::create($this->attributes($request, $org, $data, $target->name));

        return response()->json(['data' => ShareContents::resource($share)], 201);
    }

    /** Create-or-return the active share for a target (idempotent publish). */
    public function publish(Request $request): JsonResponse
    {
        $org = $this->activeOrganization($request);
        // Slug uniqueness is checked after the existing-share lookup so
        // re-publishing with the current slug returns it instead of 422.
        $data = $this->validateShare($request, checkSlugUnique: false);
        $target = $this->assertTargetInOrg($data['target_type'], $data['target_id'], $org);

        $existing = ShareLink::where('organization_id', $org->id)
            ->where('target_type', $data['target_type'])
            ->where('target_id', $data['target_id'])
            ->latest()->get()
            ->first(fn (ShareLink $s) => $s->isActive());

        if ($existing) {
            return response()->json(['data' => ShareContents::resource($existing)]);
        }

        if (! empty($data['slug'])) {
            $this->assertSlugAvailable($data['slug']);
        }

        $share = ShareLink::create($this->attributes($request, $org, $data, $target->name));

        return response()->json(['data' => ShareContents::resource($share)], 201);
    }

    public function show(Request $request, string $share): JsonResponse
    {
        return response()->json(['data' => ShareContents::resource($this->find($request, $share))]);
    }

    public function update(Request $request, string $share): JsonResponse
    {
        $model = $this->find($request, $share);
        $data = $request->validate([
            'title' => ['sometimes', 'nullable', 'string', 'max:255'],
            'slug' => ['sometimes', 'string', 'max:100', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/',
                Rule::notIn(ShareContents::RESERVED_SLUGS),
                Rule::unique('share_links', 'slug')->ignore($model->id)],
            // Present + null/empty clears the password; a string sets it.
            'password' => ['sometimes', 'nullable', 'string', 'max:255'],
            'expires_at' => ['sometimes', 'nullable', 'date', 'after:now'],
            'visibility' => ['sometimes', 'in:public,private'],
            'allow_copy' => ['sometimes', 'boolean'],
            'target_type' => ['sometimes', Rule::in(ShareContents::TARGET_TYPES)],
            'target_id' => ['sometimes', 'uuid'],
        ]);

        if (array_key_exists('target_type', $data) || array_key_exists('target_id', $data)) {
            $type = $data['target_type'] ?? $model->target_type;
            $id = $data['target_id'] ?? $model->target_id;
            $org = Organization::findOrFail($model->organization_id);
            $this->assertTargetInOrg($type, $id, $org);
            $model->target_type = $type;
            $model->target_id = $id;
        }

        foreach (['title', 'slug', 'expires_at', 'visibility', 'allow_copy'] as $field) {
            if (array_key_exists($field, $data)) {
                $model->{$field} = $data[$field];
            }
        }
        if (array_key_exists('password', $data)) {
            $model->password_hash = ! empty($data['password']) ? Hash::make($data['password']) : null;
        }
        $model->save();

        return response()->json(['data' => ShareContents::resource($model->fresh())]);
    }

    /** Destroy revokes the link; the row (and its counters) is kept. */
    public function destroy(Request $request, string $share): JsonResponse
    {
        return $this->revoke($request, $share);
    }

    public function revoke(Request $request, string $share): JsonResponse
    {
        $model = $this->find($request, $share);
        if (! $model->revoked_at) {
            $model->update(['revoked_at' => now()]);
        }

        return response()->json(['data' => array_merge(
            ShareContents::resource($model->fresh()),
            ['revoked' => true],
        )]);
    }

    public function rotateSlug(Request $request, string $share): JsonResponse
    {
        $model = $this->find($request, $share);
        $data = $request->validate([
            'slug' => ['sometimes', 'nullable', 'string', 'max:100', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/',
                Rule::notIn(ShareContents::RESERVED_SLUGS),
                Rule::unique('share_links', 'slug')->ignore($model->id)],
        ]);

        $model->update(['slug' => ! empty($data['slug'])
            ? $data['slug']
            : $this->generateSlug($model->title, $model->id)]);

        return response()->json(['data' => ShareContents::resource($model->fresh())]);
    }

    private function find(Request $request, string $id): ShareLink
    {
        $share = ShareLink::find($id);
        abort_if(! $share, 404, 'Share not found.');
        $this->assertMember($request, $share->organization_id);

        return $share;
    }

    private function validateShare(Request $request, bool $checkSlugUnique): array
    {
        $slugRules = ['nullable', 'string', 'max:100', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/',
            Rule::notIn(ShareContents::RESERVED_SLUGS)];
        if ($checkSlugUnique) {
            $slugRules[] = Rule::unique('share_links', 'slug');
        }

        return $request->validate([
            'target_type' => ['required', Rule::in(ShareContents::TARGET_TYPES)],
            'target_id' => ['required', 'uuid'],
            'title' => ['nullable', 'string', 'max:255'],
            'slug' => $slugRules,
            'password' => ['nullable', 'string', 'max:255'],
            'expires_at' => ['nullable', 'date', 'after:now'],
            'visibility' => ['nullable', 'in:public,private'],
            'allow_copy' => ['nullable', 'boolean'],
        ]);
    }

    /** Cross-org (or missing) targets are denied as 404, like other resources. */
    private function assertTargetInOrg(string $type, string $id, Organization $org): object
    {
        $target = ShareContents::targetInOrganization($type, $id, $org->id);
        abort_if(! $target, 404, 'Target not found in this organization.');

        return $target;
    }

    private function assertSlugAvailable(string $slug, ?string $ignoreId = null): void
    {
        $taken = ShareLink::where('slug', $slug)
            ->when($ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId))
            ->exists();
        if ($taken) {
            throw ValidationException::withMessages(['slug' => ['The slug has already been taken.']]);
        }
    }

    private function attributes(Request $request, Organization $org, array $data, ?string $targetName): array
    {
        return [
            'organization_id' => $org->id,
            'created_by' => $request->user()->id,
            'target_type' => $data['target_type'],
            'target_id' => $data['target_id'],
            'slug' => ! empty($data['slug']) ? $data['slug'] : $this->generateSlug($data['title'] ?? $targetName),
            'title' => $data['title'] ?? $targetName,
            'password_hash' => ! empty($data['password']) ? Hash::make($data['password']) : null,
            'expires_at' => $data['expires_at'] ?? null,
            'visibility' => $data['visibility'] ?? 'public',
            'allow_copy' => $data['allow_copy'] ?? true,
        ];
    }

    private function generateSlug(?string $base, ?string $ignoreId = null): string
    {
        $prefix = Str::slug((string) $base);
        $prefix = $prefix !== '' && ! in_array($prefix, ShareContents::RESERVED_SLUGS, true)
            ? Str::limit($prefix, 60, '')
            : 'share-link';

        do {
            $slug = $prefix.'-'.Str::lower(Str::random(8));
        } while (ShareLink::where('slug', $slug)
            ->when($ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId))->exists());

        return $slug;
    }
}
