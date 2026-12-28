<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\ScopesToOrganization;
use App\Http\Controllers\Controller;
use App\Models\License;
use App\Models\Plan;
use App\Models\Subscription;
use App\Services\BillingEntitlements;
use App\Services\OrganizationMembership;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class BillingController extends Controller
{
    use ScopesToOrganization;

    public function __construct(
        private BillingEntitlements $entitlements,
        private OrganizationMembership $membership,
    ) {}

    public function plans(): JsonResponse
    {
        $plans = Plan::where('active', true)->orderBy('price_cents')->get()
            ->map(fn (Plan $plan) => [
                'key' => $plan->key,
                'name' => $plan->name,
                'price_cents' => $plan->price_cents,
                'currency' => $plan->currency,
                'interval' => $plan->interval,
                'features' => $plan->features ?? [],
                'entitlements' => $plan->entitlements ?? [],
            ]);

        return response()->json(['data' => $plans]);
    }

    public function entitlements(Request $request): JsonResponse
    {
        $org = $this->activeOrganization($request);

        return response()->json(['data' => $this->entitlements->forOrganization($org)]);
    }

    public function checkout(Request $request): JsonResponse
    {
        $request->validate(['plan_key' => ['sometimes', 'string', 'max:64']]);

        // No payment provider is integrated yet. Never fake a checkout:
        // say so plainly until a real provider is configured and built.
        if (! config('services.billing.provider')) {
            return response()->json([
                'error' => 'provider_not_configured',
                'message' => 'No billing provider is configured on this server, so checkout is unavailable.',
            ], 503);
        }

        return response()->json([
            'error' => 'provider_not_implemented',
            'message' => 'The configured billing provider is not integrated yet, so checkout is unavailable.',
        ], 503);
    }

    public function redeemLicense(Request $request): JsonResponse
    {
        $data = $request->validate(['code' => ['required', 'string', 'max:255']]);
        $org = $this->activeOrganization($request);
        $this->membership->assertAdminOrOwner($request->user(), $org->id);

        $codeHash = hash('sha256', strtoupper(trim($data['code'])));

        $license = DB::transaction(function () use ($codeHash, $org) {
            $license = License::where('code_hash', $codeHash)->lockForUpdate()->first();

            if (! $license
                || $license->status !== 'issued'
                || $license->organization_id !== null
                || ($license->expires_at && $license->expires_at->isPast())) {
                throw ValidationException::withMessages([
                    'code' => ['This license code is invalid, expired, or already redeemed.'],
                ]);
            }

            $license->update([
                'organization_id' => $org->id,
                'status' => 'redeemed',
                'redeemed_at' => now(),
            ]);

            $plan = Plan::where('key', $license->plan_key)->first();
            $subscription = Subscription::where('organization_id', $org->id)
                ->whereIn('status', ['active', 'trialing'])
                ->latest()
                ->first();

            $attributes = [
                'plan_id' => $plan?->id,
                'plan_key' => $license->plan_key,
                'status' => 'active',
                'provider' => 'license',
                'current_period_ends_at' => $license->expires_at,
                'cancelled_at' => null,
            ];

            if ($subscription) {
                $subscription->update($attributes);
            } else {
                Subscription::create($attributes + ['organization_id' => $org->id]);
            }

            return $license;
        });

        return response()->json(['data' => [
            'redeemed' => true,
            'license' => [
                'plan_key' => $license->plan_key,
                'seats' => $license->seats,
                'expires_at' => $license->expires_at?->toIso8601String(),
            ],
            'entitlements' => $this->entitlements->forOrganization($org),
        ]]);
    }
}
