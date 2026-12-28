<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Api\BillingController as ApiBillingController;
use App\Http\Controllers\Controller;
use App\Models\Organization;
use App\Models\Plan;
use App\Services\BillingEntitlements;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class BillingController extends Controller
{
    public function __construct(private BillingEntitlements $entitlements) {}

    public function index(Request $request): Response
    {
        $org = $this->org($request);

        return Inertia::render('Billing', [
            'organization' => $org ? ['id' => $org->id, 'name' => $org->name] : null,
            'organizations' => $request->user()->organizations()->get()
                ->map(fn ($o) => ['id' => $o->id, 'name' => $o->name, 'role' => $o->pivot->role])->all(),
            'plans' => Plan::where('active', true)->orderBy('price_cents')->get()
                ->map(fn (Plan $plan) => [
                    'key' => $plan->key,
                    'name' => $plan->name,
                    'price_cents' => $plan->price_cents,
                    'currency' => $plan->currency,
                    'interval' => $plan->interval,
                    'features' => $plan->features ?? [],
                    'entitlements' => $plan->entitlements ?? [],
                ])->all(),
            'entitlements' => $org ? $this->entitlements->forOrganization($org) : null,
            'billing_error' => $request->session()->get('billing_error'),
            'provider_configured' => (bool) config('services.billing.provider'),
        ]);
    }

    public function redeem(Request $request, ApiBillingController $api): RedirectResponse
    {
        try {
            // Reuse the API logic (admin/owner guard, hash lookup, subscription update).
            $api->redeemLicense($request);
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors())->onlyInput('organization_id');
        }

        return back()->with('success', 'License redeemed. Your plan has been updated.');
    }

    public function checkout(Request $request): RedirectResponse
    {
        $request->validate(['plan_key' => ['sometimes', 'string', 'max:64']]);

        // Honest state: no payment provider is integrated yet, so there is
        // no checkout to send the user to. Never fake one.
        $message = config('services.billing.provider')
            ? 'The configured billing provider is not integrated yet, so checkout is unavailable.'
            : 'No billing provider is configured on this server, so checkout is unavailable. You can redeem a license code instead.';

        return back()->with('billing_error', $message);
    }

    private function org(Request $request): ?Organization
    {
        $organizationId = $request->input('organization_id') ?: $request->query('organization_id');
        if ($organizationId) {
            $org = $request->user()->organizations()->where('organizations.id', $organizationId)->first();
            abort_if(! $org, 404, 'Organization not found.');

            return $org;
        }

        return $request->user()->organizations()->first();
    }
}
