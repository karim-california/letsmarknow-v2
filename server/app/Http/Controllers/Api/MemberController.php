<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\OrganizationInvite;
use App\Models\User;
use App\Services\InviteAcceptor;
use App\Services\OrganizationMembership;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class MemberController extends Controller
{
    public function __construct(private OrganizationMembership $membership) {}

    public function index(Request $request, string $organization): JsonResponse
    {
        $org = $this->membership->memberOrg($request->user(), $organization);

        return response()->json(['data' => $this->membership->membersPayload($org)]);
    }

    public function updateRole(Request $request, string $organization, string $userId): JsonResponse
    {
        $org = $this->membership->memberOrg($request->user(), $organization);
        $this->membership->assertAdminOrOwner($request->user(), $org->id);

        $data = $request->validate([
            'role' => ['required', Rule::in(OrganizationMembership::ASSIGNABLE_ROLES)],
        ]);

        $member = $this->membership->member($org->id, $userId);
        abort_if(! $member, 404, 'Member not found.');
        abort_if($member->role === 'owner' || $org->owner_id === $userId, 403, 'The owner cannot be demoted.');

        $member->update(['role' => $data['role']]);

        return response()->json(['data' => [
            'organization_id' => $org->id,
            'user_id' => $userId,
            'role' => $member->role,
        ]]);
    }

    public function destroy(Request $request, string $organization, string $userId): JsonResponse
    {
        $org = $this->membership->memberOrg($request->user(), $organization);
        $this->membership->assertAdminOrOwner($request->user(), $org->id);

        $member = $this->membership->member($org->id, $userId);
        abort_if(! $member, 404, 'Member not found.');
        abort_if($member->role === 'owner' || $org->owner_id === $userId, 403, 'The owner cannot be removed.');

        $member->delete();

        return response()->json(['data' => ['removed' => true, 'user_id' => $userId]]);
    }

    public function leave(Request $request, string $organization): JsonResponse
    {
        $org = $this->membership->memberOrg($request->user(), $organization);
        $member = $this->membership->member($org->id, $request->user()->id);
        abort_if(! $member, 404, 'Member not found.');
        abort_if($member->role === 'owner' || $org->owner_id === $request->user()->id, 403, 'The owner cannot leave the organization.');

        $member->delete();

        return response()->json(['data' => ['left' => true, 'organization_id' => $org->id]]);
    }

    public function invites(Request $request, string $organization): JsonResponse
    {
        $org = $this->membership->memberOrg($request->user(), $organization);
        $this->membership->assertAdminOrOwner($request->user(), $org->id);

        $invites = OrganizationInvite::where('organization_id', $org->id)
            ->latest()
            ->get()
            ->map(fn (OrganizationInvite $invite) => $this->invitePayload($invite));

        return response()->json(['data' => $invites]);
    }

    public function storeInvite(Request $request, string $organization): JsonResponse
    {
        $org = $this->membership->memberOrg($request->user(), $organization);
        $this->membership->assertAdminOrOwner($request->user(), $org->id);

        $data = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'role' => ['sometimes', Rule::in(OrganizationMembership::ASSIGNABLE_ROLES)],
        ]);
        $email = strtolower(trim($data['email']));

        $alreadyMember = User::whereRaw('lower(email) = ?', [$email])
            ->whereHas('organizations', fn ($q) => $q->where('organizations.id', $org->id))
            ->exists();
        if ($alreadyMember) {
            throw ValidationException::withMessages(['email' => ['That person is already a member of this organization.']]);
        }

        // The plain token is returned exactly once; only its sha256 hash is stored.
        $token = Str::random(48);
        $invite = OrganizationInvite::create([
            'organization_id' => $org->id,
            'email' => $email,
            'role' => $data['role'] ?? 'member',
            'token_hash' => hash('sha256', $token),
            'invited_by' => $request->user()->id,
            'expires_at' => now()->addDays(7),
        ]);

        return response()->json(['data' => $this->invitePayload($invite) + [
            'token' => $token,
            'invite_url' => url('/invite/'.$token),
        ]], 201);
    }

    public function destroyInvite(Request $request, string $organization, string $inviteId): JsonResponse
    {
        $org = $this->membership->memberOrg($request->user(), $organization);
        $this->membership->assertAdminOrOwner($request->user(), $org->id);

        $invite = OrganizationInvite::where('organization_id', $org->id)->where('id', $inviteId)->first();
        abort_if(! $invite, 404, 'Invite not found.');
        $invite->delete();

        return response()->json(['data' => ['deleted' => true, 'id' => $inviteId]]);
    }

    public function acceptInvite(Request $request, InviteAcceptor $acceptor): JsonResponse
    {
        $data = $request->validate(['token' => ['required', 'string']]);
        $org = $acceptor->accept($request->user(), $data['token']);

        return response()->json(['data' => [
            'organization' => $org,
            'role' => $this->membership->role($request->user(), $org->id),
        ]]);
    }

    private function invitePayload(OrganizationInvite $invite): array
    {
        return [
            'id' => $invite->id,
            'organization_id' => $invite->organization_id,
            'email' => $invite->email,
            'role' => $invite->role,
            'invited_by' => $invite->invited_by,
            'expires_at' => $invite->expires_at?->toIso8601String(),
            'accepted_at' => $invite->accepted_at?->toIso8601String(),
            'created_at' => $invite->created_at?->toIso8601String(),
        ];
    }
}
