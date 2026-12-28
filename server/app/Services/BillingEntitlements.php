<?php

namespace App\Services;

use App\Models\License;
use App\Models\Organization;
use App\Models\Plan;
use App\Models\Subscription;

/**
 * Resolves an organization's real plan and entitlements:
 * active subscription first, then a redeemed license, else the free plan.
 * Limits come from the seeded plans table; the defaults below mirror the
 * seeder and only apply when plans have not been seeded yet.
 */
class BillingEntitlements
{
    public const DEFAULT_ENTITLEMENTS = [
        'free' => ['max_spaces' => 3, 'max_collections' => 10, 'max_items' => 100, 'max_members' => 1, 'max_share_links' => 3],
        'pro' => ['max_spaces' => 25, 'max_collections' => 200, 'max_items' => 10000, 'max_members' => 5, 'max_share_links' => 100],
        'team' => ['max_spaces' => 100, 'max_collections' => 1000, 'max_items' => 50000, 'max_members' => 25, 'max_share_links' => 500],
        'lifetime' => ['max_spaces' => null, 'max_collections' => null, 'max_items' => null, 'max_members' => 5, 'max_share_links' => null],
    ];

    /** @return array<string, mixed> */
    public function forOrganization(Organization $org): array
    {
        $subscription = Subscription::where('organization_id', $org->id)
            ->whereIn('status', ['active', 'trialing'])
            ->where(fn ($q) => $q->whereNull('current_period_ends_at')->orWhere('current_period_ends_at', '>', now()))
            ->latest()
            ->first();

        $license = License::where('organization_id', $org->id)
            ->where('status', 'redeemed')
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->latest('redeemed_at')
            ->first();

        if ($subscription) {
            $planKey = $subscription->plan_key;
            $source = 'subscription';
        } elseif ($license) {
            $planKey = $license->plan_key;
            $source = 'license';
        } else {
            $planKey = 'free';
            $source = 'free';
        }

        $plan = Plan::where('key', $planKey)->first();

        return [
            'organization_id' => $org->id,
            'plan_key' => $planKey,
            'source' => $source,
            'plan' => $plan ? [
                'key' => $plan->key,
                'name' => $plan->name,
                'price_cents' => $plan->price_cents,
                'currency' => $plan->currency,
                'interval' => $plan->interval,
                'features' => $plan->features ?? [],
            ] : ['key' => $planKey, 'name' => ucfirst($planKey)],
            'entitlements' => $plan?->entitlements ?? self::DEFAULT_ENTITLEMENTS[$planKey] ?? self::DEFAULT_ENTITLEMENTS['free'],
            'subscription' => $subscription ? [
                'plan_key' => $subscription->plan_key,
                'status' => $subscription->status,
                'provider' => $subscription->provider,
                'current_period_ends_at' => $subscription->current_period_ends_at?->toIso8601String(),
            ] : null,
            'license' => $license ? [
                'plan_key' => $license->plan_key,
                'seats' => $license->seats,
                'expires_at' => $license->expires_at?->toIso8601String(),
                'redeemed_at' => $license->redeemed_at?->toIso8601String(),
            ] : null,
        ];
    }
}
