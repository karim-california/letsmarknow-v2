<?php

namespace App\Services;

use App\Models\Organization;
use App\Models\OrganizationMember;
use App\Models\User;

/** Shared member/role lookups and guards for the API and web team pages. */
class OrganizationMembership
{
    public const ROLES = ['owner', 'admin', 'member', 'viewer'];

    /** Roles that may be granted via invite or role change (never owner). */
    public const ASSIGNABLE_ROLES = ['admin', 'member', 'viewer'];

    /** Resolve an org the user belongs to, else 404 (no existence leak). */
    public function memberOrg(User $user, string $organizationId): Organization
    {
        $org = $user->organizations()->where('organizations.id', $organizationId)->first();
        abort_if(! $org, 404, 'Organization not found.');

        return $org;
    }

    public function role(User $user, string $organizationId): ?string
    {
        return OrganizationMember::where('organization_id', $organizationId)
            ->where('user_id', $user->id)
            ->value('role');
    }

    public function member(string $organizationId, string $userId): ?OrganizationMember
    {
        return OrganizationMember::where('organization_id', $organizationId)
            ->where('user_id', $userId)
            ->first();
    }

    public function isAdminOrOwner(User $user, string $organizationId): bool
    {
        return in_array($this->role($user, $organizationId), ['owner', 'admin'], true);
    }

    public function assertAdminOrOwner(User $user, string $organizationId): void
    {
        abort_unless($this->isAdminOrOwner($user, $organizationId), 403, 'Only an owner or admin can do this.');
    }

    /** @return array<int, array<string, mixed>> */
    public function membersPayload(Organization $org): array
    {
        return $org->members()->orderBy('organization_members.created_at')->get()
            ->map(fn (User $member) => [
                'id' => $member->id,
                'user_id' => $member->id,
                'name' => $member->name,
                'email' => $member->email,
                'role' => $member->pivot->role,
                'joined_at' => $member->pivot->created_at?->toIso8601String(),
                'user' => ['id' => $member->id, 'name' => $member->name, 'email' => $member->email],
            ])->all();
    }
}
