<?php

namespace App\Support;

use App\Models\Collection;
use App\Models\Group;
use App\Models\Item;
use App\Models\ShareLink;
use App\Models\Space;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

/**
 * Shared resolution/serialization for share links: used by the public API
 * and the public web page so both enforce identical gating and contents.
 *
 * Contents shape (all levels filtered to the share's organization):
 *   target:      {type, id, name}
 *   spaces:      [space + collections[]]        (space target only)
 *   collections: [collection + groups[], items[]] (collection target only;
 *                nested under spaces for a space target)
 *   groups:      [group + items[]]              (group target only; nested
 *                under collections otherwise)
 *   items:       flat list of every item in the target
 * A collection's own `items` are its ungrouped items; grouped items live
 * under their group (and in the flat `items` list).
 */
class ShareContents
{
    public const RESERVED_SLUGS = [
        'admin', 'api', 'app', 'login', 'signup', 'share', 'invite',
        'billing', 'account', 'team', 'settings', 'import-export',
        'health', 'up',
    ];

    public const TARGET_TYPES = ['space', 'collection', 'group'];

    /** Active (public, not revoked, not expired) share or 404. */
    public static function findActiveOrFail(string $slug): ShareLink
    {
        $share = ShareLink::where('slug', $slug)->first();
        abort_if(! $share || ! $share->isActive(), 404, 'Share not found.');

        return $share;
    }

    public static function sessionKey(ShareLink $share): string
    {
        // Keyed by slug so rotating the slug requires unlocking again.
        return 'share_unlocked:'.$share->slug;
    }

    public static function isUnlocked(Request $request, ShareLink $share): bool
    {
        if (! $share->password_hash) {
            return true;
        }
        if ($request->hasSession() && $request->session()->get(self::sessionKey($share))) {
            return true;
        }
        $password = $request->input('password');

        return is_string($password) && $password !== ''
            && Hash::check($password, $share->password_hash);
    }

    /** Public metadata: never includes password_hash or contents. */
    public static function metadata(ShareLink $share): array
    {
        return [
            'id' => $share->id,
            'slug' => $share->slug,
            'title' => $share->title,
            'target_type' => $share->target_type,
            'target_id' => $share->target_id,
            'has_password' => (bool) $share->password_hash,
            'expires_at' => $share->expires_at?->toIso8601String(),
            'allow_copy' => (bool) $share->allow_copy,
            'visibility' => $share->visibility,
            'view_count' => (int) $share->view_count,
            'click_count' => (int) $share->click_count,
            'url' => url('/share/'.$share->slug),
        ];
    }

    /** Owner-facing representation for the authenticated CRUD API. */
    public static function resource(ShareLink $share): array
    {
        return array_merge(self::metadata($share), [
            'organization_id' => $share->organization_id,
            'created_by' => $share->created_by,
            'is_active' => $share->isActive(),
            'revoked_at' => $share->revoked_at?->toIso8601String(),
            'created_at' => $share->created_at?->toIso8601String(),
            'updated_at' => $share->updated_at?->toIso8601String(),
        ]);
    }

    /** Target model if it exists in the given organization, else null. */
    public static function targetInOrganization(string $type, string $id, string $organizationId): Space|Collection|Group|null
    {
        $model = match ($type) {
            'space' => Space::class,
            'collection' => Collection::class,
            'group' => Group::class,
            default => null,
        };
        if (! $model) {
            return null;
        }

        return $model::where('id', $id)->where('organization_id', $organizationId)->first();
    }

    public static function contents(ShareLink $share): array
    {
        $orgId = $share->organization_id;
        $target = self::targetInOrganization($share->target_type, $share->target_id, $orgId);
        abort_if(! $target, 404, 'Share target not found.');

        $spaces = [];
        $collections = [];
        $groups = [];
        $flatItems = [];

        if ($share->target_type === 'space') {
            $space = self::spaceTree($target, $orgId, $flatItems);
            $spaces = [$space];
        } elseif ($share->target_type === 'collection') {
            $collections = [self::collectionTree($target, $orgId, $flatItems)];
        } else {
            $groups = [self::groupTree($target, $orgId, $flatItems)];
        }

        return [
            'target' => [
                'type' => $share->target_type,
                'id' => $target->id,
                'name' => $target->name,
            ],
            'spaces' => $spaces,
            'collections' => $collections,
            'groups' => $groups,
            'items' => $flatItems,
        ];
    }

    /** @return string[] ids of every item inside the target */
    public static function itemIds(ShareLink $share): array
    {
        return array_column(self::contents($share)['items'], 'id');
    }

    private static function spaceTree(Space $space, string $orgId, array &$flatItems): array
    {
        $collections = Collection::where('organization_id', $orgId)
            ->where('space_id', $space->id)->orderBy('position')->get()
            ->map(function (Collection $c) use ($orgId, &$flatItems) { return self::collectionTree($c, $orgId, $flatItems); })
            ->all();

        return [
            'id' => $space->id,
            'name' => $space->name,
            'description' => $space->description,
            'icon' => $space->icon,
            'color' => $space->color,
            'collections' => $collections,
        ];
    }

    private static function collectionTree(Collection $collection, string $orgId, array &$flatItems): array
    {
        $groups = Group::where('organization_id', $orgId)
            ->where('collection_id', $collection->id)->orderBy('position')->get()
            ->map(function (Group $g) use ($orgId, &$flatItems) { return self::groupTree($g, $orgId, $flatItems); })
            ->all();

        $ungrouped = Item::where('organization_id', $orgId)
            ->where('collection_id', $collection->id)
            ->whereNull('group_id')->orderBy('position')->get()
            ->map(function (Item $item) use (&$flatItems) {
                $data = self::itemData($item);
                $flatItems[] = $data;

                return $data;
            })->all();

        return [
            'id' => $collection->id,
            'space_id' => $collection->space_id,
            'name' => $collection->name,
            'description' => $collection->description,
            'color' => $collection->color,
            'groups' => $groups,
            'items' => $ungrouped,
        ];
    }

    private static function groupTree(Group $group, string $orgId, array &$flatItems): array
    {
        $items = Item::where('organization_id', $orgId)
            ->where('group_id', $group->id)->orderBy('position')->get()
            ->map(function (Item $item) use (&$flatItems) {
                $data = self::itemData($item);
                $flatItems[] = $data;

                return $data;
            })->all();

        return [
            'id' => $group->id,
            'space_id' => $group->space_id,
            'collection_id' => $group->collection_id,
            'name' => $group->name,
            'color' => $group->color,
            'items' => $items,
        ];
    }

    private static function itemData(Item $item): array
    {
        return [
            'id' => $item->id,
            'space_id' => $item->space_id,
            'collection_id' => $item->collection_id,
            'group_id' => $item->group_id,
            'title' => $item->title,
            'url' => $item->url,
            'domain' => $item->domain,
            'description' => $item->description,
            'favicon_url' => $item->favicon_url,
            'color' => $item->color,
            'position' => $item->position,
        ];
    }
}
