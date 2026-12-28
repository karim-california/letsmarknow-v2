<?php

namespace Database\Seeders;

use App\Models\FeatureFlag;
use App\Models\Plan;
use App\Services\BillingEntitlements;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed plans, feature flags, and (while DEMO_USER_ENABLED) the default
     * demo user. All idempotent; runs on first request via AutoMigrator.
     */
    public function run(): void
    {
        $this->call(DemoUserSeeder::class);

        $plans = [
            [
                'key' => 'free', 'name' => 'Free', 'price_cents' => 0, 'interval' => 'month',
                'features' => ['3 spaces', '100 saved items', 'Basic sharing'],
            ],
            [
                'key' => 'pro', 'name' => 'Pro', 'price_cents' => 800, 'interval' => 'month',
                'features' => ['25 spaces', '10,000 saved items', 'Advanced sharing', 'Priority support'],
            ],
            [
                'key' => 'team', 'name' => 'Team', 'price_cents' => 1500, 'interval' => 'month',
                'features' => ['100 spaces', '50,000 saved items', '25 members', 'Team sharing'],
            ],
            [
                'key' => 'lifetime', 'name' => 'Lifetime', 'price_cents' => 19900, 'interval' => 'one_time',
                'features' => ['Unlimited spaces and items', 'All Pro features', 'Pay once'],
            ],
        ];

        foreach ($plans as $plan) {
            Plan::updateOrCreate(
                ['key' => $plan['key']],
                $plan + [
                    'currency' => 'USD',
                    'entitlements' => BillingEntitlements::DEFAULT_ENTITLEMENTS[$plan['key']],
                    'active' => true,
                ],
            );
        }

        $flags = [
            ['key' => 'new_dashboard', 'name' => 'New dashboard', 'description' => 'Redesigned dashboard layout.', 'enabled' => true, 'rollout_percentage' => 100],
            ['key' => 'beta_search', 'name' => 'Beta search', 'description' => 'New search experience, gradual rollout.', 'enabled' => true, 'rollout_percentage' => 50],
            ['key' => 'experimental_mindmap', 'name' => 'Experimental mindmap', 'description' => 'Mindmap view for collections.', 'enabled' => false, 'rollout_percentage' => 0],
            ['key' => 'bug_report_recorder', 'name' => 'Bug report recorder', 'description' => 'In-app bug report recording.', 'enabled' => true, 'rollout_percentage' => 100],
        ];

        foreach ($flags as $flag) {
            FeatureFlag::updateOrCreate(['key' => $flag['key']], $flag + ['rules' => null]);
        }
    }
}
