<?php

namespace Database\Seeders;

use App\Models\Collection;
use App\Models\Item;
use App\Models\Space;
use App\Models\User;
use App\Services\WorkspaceProvisioner;
use Illuminate\Database\Seeder;

/**
 * Seeds the default demo user for easy first login (Alice, 28-Dec-26).
 *
 * Idempotent and non-destructive: if the demo user already exists, this
 * does nothing - the password is never reset and sample data is never
 * duplicated, so changing the demo password sticks across deploys.
 * Disable with DEMO_USER_ENABLED=false (no seeding, no login prefill).
 */
class DemoUserSeeder extends Seeder
{
    public function run(): void
    {
        $provisioner = app(WorkspaceProvisioner::class);
        if (! config('demo.enabled', true)) {
            return;
        }

        $email = (string) config('demo.email');
        if (User::where('email', $email)->exists()) {
            return;
        }

        $user = User::create([
            'name' => (string) config('demo.name'),
            'email' => $email,
            'password' => (string) config('demo.password'), // hashed by cast
        ]);
        $user->forceFill(['email_verified_at' => now()])->save();

        // Same provisioning as signup: organization + Personal space +
        // Quick Saves collection.
        $org = $provisioner->provision($user);
        $space = Space::where('organization_id', $org->id)->where('slug', 'personal')->first();
        $collection = Collection::where('organization_id', $org->id)->where('slug', 'quick-saves')->first();

        $samples = [
            [
                'title' => 'LetsMarkNow',
                'url' => 'https://letsmarknow.riseup-asia.co/',
                'domain' => 'letsmarknow.riseup-asia.co',
                'description' => 'Your LetsMarkNow home. Save pages here from the Chrome extension.',
            ],
            [
                'title' => 'Laravel documentation',
                'url' => 'https://laravel.com/docs',
                'domain' => 'laravel.com',
                'description' => 'Sample saved item - delete me anytime.',
            ],
            [
                'title' => 'Example domain',
                'url' => 'https://example.com/',
                'domain' => 'example.com',
                'description' => 'Another sample so the dashboard is not empty on first login.',
            ],
        ];

        foreach ($samples as $i => $sample) {
            Item::create($sample + [
                'organization_id' => $org->id,
                'space_id' => $space?->id,
                'collection_id' => $collection?->id,
                'position' => $i,
                'is_starred' => $i === 0,
                'source' => 'demo-seed',
            ]);
        }
    }
}
