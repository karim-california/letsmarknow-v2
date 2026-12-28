<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Organization;
use App\Models\OrganizationInvite;
use App\Models\User;
use App\Services\OrganizationMembership;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class TeamController extends Controller
{
    public function __construct(private OrganizationMembership $membership) {}

    public function index(Request $request): Response
    {
        $org = $this->org($request);
        $isAdmin = $org && $this->membership->isAdminOrOwner($request->user(), $org->id);

        return Inertia::render('Team', [
            'organization' => $org ? ['id' => $org->id, 'name' => $org->name, 'owner_id' => $org->owner_id] : null,
            'organizations' => $request->user()->organizations()->get()
                ->map(fn ($o) => ['id' => $o->id, 'name' => $o->name, 'role' => $o->pivot->role])->all(),
            'members' => $org ? $this->membership->membersPayload($org) : [],
            'invites' => $org && $isAdmin
                ? OrganizationInvite::where('organization_id', $org->id)->latest()->get()
                    ->map(fn (OrganizationInvite $invite) => [
                        'id' => $invite->id,
                        'email' => $invite->email,
                        'role' => $invite->role,
                        'expires_at' => $invite->expires_at?->toIso8601String(),
                        'accepted_at' => $invite->accepted_at?->toIso8601String(),
                    ])->all()
                : [],
            'current_role' => $org ? $this->membership->role($request->user(), $org->id) : null,
            // Shown exactly once, right after creating an invite (flash data).
            'invite_token' => $request->session()->get('invite_token'),
            'invite_url' => $request->session()->get('invite_url'),
            'invite_email' => $request->session()->get('invite_email'),
        ]);
    }

    public function storeInvite(Request $request): RedirectResponse
    {
        $org = $this->org($request, required: true);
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

        $token = Str::random(48);
        OrganizationInvite::create([
            'organization_id' => $org->id,
            'email' => $email,
            'role' => $data['role'] ?? 'member',
            'token_hash' => hash('sha256', $token),
            'invited_by' => $request->user()->id,
            'expires_at' => now()->addDays(7),
        ]);

        return back()
            ->with('success', "Invite created for {$email}. Copy the invite link now; it is shown only once.")
            ->with('invite_token', $token)
            ->with('invite_url', url('/invite/'.$token))
            ->with('invite_email', $email);
    }

    public function updateRole(Request $request, string $userId): RedirectResponse
    {
        $org = $this->org($request, required: true);
        $this->membership->assertAdminOrOwner($request->user(), $org->id);
        $data = $request->validate([
            'role' => ['required', Rule::in(OrganizationMembership::ASSIGNABLE_ROLES)],
        ]);

        $member = $this->membership->member($org->id, $userId);
        abort_if(! $member, 404, 'Member not found.');
        abort_if($member->role === 'owner' || $org->owner_id === $userId, 403, 'The owner cannot be demoted.');

        $member->update(['role' => $data['role']]);

        return back()->with('success', 'Member role updated.');
    }

    public function destroyMember(Request $request, string $userId): RedirectResponse
    {
        $org = $this->org($request, required: true);
        $this->membership->assertAdminOrOwner($request->user(), $org->id);

        $member = $this->membership->member($org->id, $userId);
        abort_if(! $member, 404, 'Member not found.');
        abort_if($member->role === 'owner' || $org->owner_id === $userId, 403, 'The owner cannot be removed.');

        $member->delete();

        return back()->with('success', 'Member removed.');
    }

    public function destroyInvite(Request $request, string $inviteId): RedirectResponse
    {
        $org = $this->org($request, required: true);
        $this->membership->assertAdminOrOwner($request->user(), $org->id);

        $invite = OrganizationInvite::where('organization_id', $org->id)->where('id', $inviteId)->first();
        abort_if(! $invite, 404, 'Invite not found.');
        $invite->delete();

        return back()->with('success', 'Invite deleted.');
    }

    public function leave(Request $request): RedirectResponse
    {
        $org = $this->org($request, required: true);
        $member = $this->membership->member($org->id, $request->user()->id);
        abort_if(! $member, 404, 'Member not found.');
        abort_if($member->role === 'owner' || $org->owner_id === $request->user()->id, 403, 'The owner cannot leave the organization.');

        $member->delete();

        return redirect('/app')->with('success', "You left {$org->name}.");
    }

    private function org(Request $request, bool $required = false): ?Organization
    {
        $organizationId = $request->input('organization_id') ?: $request->query('organization_id');
        $org = $organizationId
            ? $this->membership->memberOrg($request->user(), (string) $organizationId)
            : $request->user()->organizations()->first();

        abort_if($required && ! $org, 404, 'No organization found.');

        return $org;
    }
}
