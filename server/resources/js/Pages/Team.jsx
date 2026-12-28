import { Head, router, useForm, usePage } from '@inertiajs/react';
import AppNav, { Flash } from '../Components/AppNav';

export default function Team({ organization, organizations, members, invites, current_role, invite_url, invite_email }) {
    const { auth } = usePage().props;
    const isAdmin = ['owner', 'admin'].includes(current_role);
    const invite = useForm({ organization_id: organization?.id || '', email: '', role: 'member' });

    if (!organization) {
        return (
            <main className="min-h-screen bg-slate-50 text-slate-900">
                <Head title="Team" /><AppNav title="Team" />
                <p className="mx-auto max-w-3xl px-6 py-8 text-slate-500">You are not a member of any organization yet.</p>
            </main>
        );
    }

    const changeRole = (userId, role) =>
        router.patch(`/team/members/${userId}`, { organization_id: organization.id, role });
    const remove = (member) => {
        if (window.confirm(`Remove ${member.email} from ${organization.name}?`)) {
            router.delete(`/team/members/${member.user_id}`, { data: { organization_id: organization.id } });
        }
    };

    return (
        <main className="min-h-screen bg-slate-50 text-slate-900">
            <Head title="Team" />
            <AppNav title="Team" />
            <div className="mx-auto max-w-3xl space-y-6 px-6 py-8">
                <Flash />

                {organizations.length > 1 && (
                    <label className="block text-sm font-medium">Organization
                        <select value={organization.id}
                            onChange={(e) => router.get('/team', { organization_id: e.target.value })}
                            className="mt-1 rounded border border-slate-300 bg-white px-3 py-2">
                            {organizations.map((org) => <option key={org.id} value={org.id}>{org.name} ({org.role})</option>)}
                        </select>
                    </label>
                )}

                {invite_url && (
                    <section className="rounded-xl border border-amber-300 bg-amber-50 p-6">
                        <h2 className="font-semibold">Invite link for {invite_email}</h2>
                        <p className="mt-1 text-sm text-slate-600">
                            Copy and send this link now. It is shown only once and expires in 7 days.
                        </p>
                        <div className="mt-3 flex gap-2">
                            <input readOnly value={invite_url} onFocus={(e) => e.target.select()}
                                className="w-full rounded border border-slate-300 bg-white px-3 py-2 text-sm" />
                            <button onClick={() => navigator.clipboard?.writeText(invite_url)}
                                className="shrink-0 rounded bg-indigo-600 px-4 py-2 text-sm font-medium text-white">Copy</button>
                        </div>
                    </section>
                )}

                <section className="rounded-xl bg-white p-6 shadow-sm">
                    <h2 className="font-semibold">Members of {organization.name}</h2>
                    <ul className="mt-4 divide-y">
                        {members.map((member) => (
                            <li key={member.user_id} className="flex flex-wrap items-center justify-between gap-3 py-3">
                                <div>
                                    <p className="text-sm font-medium">{member.name}{member.user_id === auth.user?.id ? ' (you)' : ''}</p>
                                    <p className="text-sm text-slate-500">{member.email}</p>
                                </div>
                                <div className="flex items-center gap-2">
                                    {isAdmin && member.role !== 'owner' ? (
                                        <>
                                            <select value={member.role} onChange={(e) => changeRole(member.user_id, e.target.value)}
                                                className="rounded border border-slate-300 px-2 py-1 text-sm">
                                                <option value="admin">Admin</option>
                                                <option value="member">Member</option>
                                                <option value="viewer">Viewer</option>
                                            </select>
                                            <button onClick={() => remove(member)} className="text-sm font-medium text-red-600">Remove</button>
                                        </>
                                    ) : (
                                        <span className="rounded bg-slate-100 px-2 py-1 text-xs font-medium capitalize">{member.role}</span>
                                    )}
                                </div>
                            </li>
                        ))}
                    </ul>
                    {current_role !== 'owner' && (
                        <button onClick={() => window.confirm(`Leave ${organization.name}?`) &&
                            router.post('/team/leave', { organization_id: organization.id })}
                            className="mt-4 text-sm font-medium text-red-600">Leave organization</button>
                    )}
                </section>

                {isAdmin && (
                    <section className="rounded-xl bg-white p-6 shadow-sm">
                        <h2 className="font-semibold">Invite someone</h2>
                        <form onSubmit={(e) => { e.preventDefault(); invite.post('/team/invites', { onSuccess: () => invite.reset('email') }); }}
                            className="mt-4 flex flex-wrap gap-2">
                            <input type="email" required placeholder="teammate@example.com" value={invite.data.email}
                                onChange={(e) => invite.setData('email', e.target.value)}
                                className="min-w-56 flex-1 rounded border border-slate-300 px-3 py-2" />
                            <select value={invite.data.role} onChange={(e) => invite.setData('role', e.target.value)}
                                className="rounded border border-slate-300 px-3 py-2">
                                <option value="admin">Admin</option>
                                <option value="member">Member</option>
                                <option value="viewer">Viewer</option>
                            </select>
                            <button disabled={invite.processing}
                                className="rounded bg-indigo-600 px-4 py-2 text-sm font-medium text-white disabled:opacity-50">
                                Create invite
                            </button>
                            {invite.errors.email && <p className="w-full text-sm text-red-600">{invite.errors.email}</p>}
                        </form>

                        {invites.length > 0 && (
                            <>
                                <h3 className="mt-6 text-sm font-semibold">Pending invites</h3>
                                <ul className="mt-2 divide-y">
                                    {invites.map((pending) => (
                                        <li key={pending.id} className="flex items-center justify-between py-2 text-sm">
                                            <span>{pending.email} <span className="text-slate-500">({pending.role})</span>
                                                {pending.accepted_at
                                                    ? <span className="ml-2 text-green-700">accepted</span>
                                                    : <span className="ml-2 text-slate-400">expires {new Date(pending.expires_at).toLocaleDateString()}</span>}
                                            </span>
                                            {!pending.accepted_at && (
                                                <button onClick={() => router.delete(`/team/invites/${pending.id}`, { data: { organization_id: organization.id } })}
                                                    className="font-medium text-red-600">Delete</button>
                                            )}
                                        </li>
                                    ))}
                                </ul>
                            </>
                        )}
                    </section>
                )}
            </div>
        </main>
    );
}
