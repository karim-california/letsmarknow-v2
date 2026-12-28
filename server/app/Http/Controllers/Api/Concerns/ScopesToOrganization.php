<?php

namespace App\Http\Controllers\Api\Concerns;

use App\Models\Organization;
use Illuminate\Http\Request;

trait ScopesToOrganization
{
    /** Resolve active org: X-Organization-Id header, else user's first org. Non-member => 404. */
    protected function activeOrganization(Request $request): Organization
    {
        $user = $request->user();
        $orgId = $request->header('X-Organization-Id') ?: $request->input('organization_id');

        if ($orgId) {
            $org = $user->organizations()->where('organizations.id', $orgId)->first();
            abort_if(! $org, 404, 'Organization not found.');
            return $org;
        }

        $org = $user->organizations()->first();
        abort_if(! $org, 404, 'No organization found for this user.');
        return $org;
    }

    protected function assertMember(Request $request, ?string $organizationId): void
    {
        abort_if(! $organizationId || ! $request->user()->isMemberOf($organizationId), 404, 'Not found.');
    }
}
