<?php

namespace App\Services;

use App\Models\Organization;
use App\Models\OrganizationInvite;
use App\Models\OrganizationMember;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Accepts an organization invite by its plain token (only the hash is stored). */
class InviteAcceptor
{
    public function findByToken(string $token): ?OrganizationInvite
    {
        if ($token === '') {
            return null;
        }

        return OrganizationInvite::with('organization')
            ->where('token_hash', hash('sha256', $token))
            ->first();
    }

    /** @throws ValidationException on invalid, expired, used, or email-mismatched invites. */
    public function accept(User $user, string $token): Organization
    {
        $invite = $this->findByToken($token);

        if (! $invite) {
            throw ValidationException::withMessages(['token' => ['This invite is invalid.']]);
        }
        if ($invite->accepted_at) {
            throw ValidationException::withMessages(['token' => ['This invite has already been used.']]);
        }
        if ($invite->expires_at && $invite->expires_at->isPast()) {
            throw ValidationException::withMessages(['token' => ['This invite has expired.']]);
        }
        if (strtolower($invite->email) !== strtolower($user->email)) {
            throw ValidationException::withMessages(['token' => ['This invite was sent to a different email address.']]);
        }

        return DB::transaction(function () use ($user, $invite) {
            $role = in_array($invite->role, OrganizationMembership::ASSIGNABLE_ROLES, true)
                ? $invite->role
                : 'member';

            OrganizationMember::firstOrCreate(
                ['organization_id' => $invite->organization_id, 'user_id' => $user->id],
                ['role' => $role],
            );
            $invite->update(['accepted_at' => now()]);

            return $invite->organization;
        });
    }
}
