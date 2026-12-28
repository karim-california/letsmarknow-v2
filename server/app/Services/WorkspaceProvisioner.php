<?php

namespace App\Services;

use App\Models\Collection;
use App\Models\Organization;
use App\Models\OrganizationMember;
use App\Models\Space;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class WorkspaceProvisioner
{
    /** Create personal org + default space + Quick Saves collection for a new user. */
    public function provision(User $user): Organization
    {
        return DB::transaction(function () use ($user) {
            $base = Str::slug($user->name) ?: 'workspace';
            $slug = $base;
            $i = 2;
            while (Organization::withTrashed()->where('slug', $slug)->exists()) {
                $slug = $base.'-'.$i++;
            }

            $org = Organization::create([
                'owner_id' => $user->id,
                'name' => $user->name.' Workspace',
                'slug' => $slug,
            ]);

            OrganizationMember::create([
                'organization_id' => $org->id,
                'user_id' => $user->id,
                'role' => 'owner',
            ]);

            $space = Space::create([
                'organization_id' => $org->id,
                'name' => 'Personal',
                'slug' => 'personal',
                'position' => 0,
                'visibility' => 'private',
            ]);

            Collection::create([
                'organization_id' => $org->id,
                'space_id' => $space->id,
                'name' => 'Quick Saves',
                'slug' => 'quick-saves',
                'position' => 0,
            ]);

            return $org;
        });
    }
}
