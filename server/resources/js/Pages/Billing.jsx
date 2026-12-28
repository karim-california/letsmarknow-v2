import { Head, router, useForm } from '@inertiajs/react';
import AppNav, { Flash } from '../Components/AppNav';

function price(plan) {
    if (plan.price_cents === 0) return 'Free';
    const amount = `$${(plan.price_cents / 100).toFixed(plan.price_cents % 100 ? 2 : 0)}`;
    return plan.interval === 'one_time' ? `${amount} once` : `${amount}/${plan.interval}`;
}

function limit(value) {
    return value === null || value === undefined ? 'Unlimited' : value.toLocaleString();
}

export default function Billing({ organization, organizations, plans, entitlements, billing_error }) {
    const redeem = useForm({ organization_id: organization?.id || '', code: '' });
    const currentKey = entitlements?.plan_key || 'free';
    const limits = entitlements?.entitlements || {};

    return (
        <main className="min-h-screen bg-slate-50 text-slate-900">
            <Head title="Billing" />
            <AppNav title="Billing" />
            <div className="mx-auto max-w-4xl space-y-6 px-6 py-8">
                <Flash />
                {billing_error && <p className="rounded bg-amber-50 px-4 py-2 text-sm text-amber-800">{billing_error}</p>}

                {organizations.length > 1 && (
                    <label className="block text-sm font-medium">Organization
                        <select value={organization?.id || ''}
                            onChange={(e) => router.get('/billing', { organization_id: e.target.value })}
                            className="mt-1 rounded border border-slate-300 bg-white px-3 py-2">
                            {organizations.map((org) => <option key={org.id} value={org.id}>{org.name} ({org.role})</option>)}
                        </select>
                    </label>
                )}

                <section className="rounded-xl bg-white p-6 shadow-sm">
                    <h2 className="font-semibold">Current plan{organization ? ` for ${organization.name}` : ''}</h2>
                    <p className="mt-2 text-2xl font-bold capitalize">{entitlements?.plan?.name || currentKey}</p>
                    <p className="text-sm text-slate-500">
                        Source: {entitlements?.source || 'free'}
                        {entitlements?.license ? ` · license seats: ${entitlements.license.seats}` : ''}
                        {entitlements?.subscription?.current_period_ends_at
                            ? ` · renews/ends ${new Date(entitlements.subscription.current_period_ends_at).toLocaleDateString()}` : ''}
                    </p>
                    <dl className="mt-4 grid grid-cols-2 gap-3 text-sm sm:grid-cols-3">
                        {[
                            ['Spaces', limits.max_spaces],
                            ['Collections', limits.max_collections],
                            ['Saved items', limits.max_items],
                            ['Members', limits.max_members],
                            ['Share links', limits.max_share_links],
                        ].map(([label, value]) => (
                            <div key={label} className="rounded bg-slate-50 p-3">
                                <dt className="text-slate-500">{label}</dt>
                                <dd className="font-semibold">{limit(value)}</dd>
                            </div>
                        ))}
                    </dl>
                </section>

                <section className="grid gap-4 sm:grid-cols-2">
                    {plans.map((plan) => (
                        <article key={plan.key} className={`rounded-xl bg-white p-6 shadow-sm ${plan.key === currentKey ? 'ring-2 ring-indigo-600' : ''}`}>
                            <h3 className="font-semibold">{plan.name}{plan.key === currentKey ? ' (current)' : ''}</h3>
                            <p className="mt-1 text-xl font-bold">{price(plan)}</p>
                            <ul className="mt-3 space-y-1 text-sm text-slate-600">
                                {(plan.features || []).map((feature) => <li key={feature}>{feature}</li>)}
                            </ul>
                            {plan.key !== currentKey && plan.price_cents > 0 && (
                                <button onClick={() => router.post('/billing/checkout', { organization_id: organization?.id, plan_key: plan.key })}
                                    className="mt-4 rounded bg-indigo-600 px-4 py-2 text-sm font-medium text-white">
                                    Upgrade to {plan.name}
                                </button>
                            )}
                        </article>
                    ))}
                </section>

                <section className="rounded-xl bg-white p-6 shadow-sm">
                    <h2 className="font-semibold">Redeem a license code</h2>
                    <p className="mt-1 text-sm text-slate-500">Have a code like LMNL-XXXX-XXXX-XXXX? Redeem it to activate that plan for this organization.</p>
                    <form onSubmit={(e) => { e.preventDefault(); redeem.post('/billing/redeem', { onSuccess: () => redeem.reset('code') }); }}
                        className="mt-4 flex flex-wrap gap-2">
                        <input required placeholder="LMNL-XXXX-XXXX-XXXX" value={redeem.data.code}
                            onChange={(e) => redeem.setData('code', e.target.value)}
                            className="min-w-64 flex-1 rounded border border-slate-300 px-3 py-2 font-mono text-sm uppercase" />
                        <button disabled={redeem.processing}
                            className="rounded bg-indigo-600 px-4 py-2 text-sm font-medium text-white disabled:opacity-50">
                            Redeem
                        </button>
                        {redeem.errors.code && <p className="w-full text-sm text-red-600">{redeem.errors.code}</p>}
                    </form>
                </section>
            </div>
        </main>
    );
}
