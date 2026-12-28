import { Head, useForm } from '@inertiajs/react';
import AppNav, { Flash } from '../Components/AppNav';

const input = 'mt-1 w-full rounded border border-slate-300 px-3 py-2';
const button = 'rounded bg-indigo-600 px-4 py-2 text-sm font-medium text-white disabled:opacity-50';

export default function Account({ account }) {
    const prefs = account.preferences || {};
    const profile = useForm({ name: account.name });
    const password = useForm({ current_password: '', password: '', password_confirmation: '' });
    const preferences = useForm({
        preferences: {
            theme: prefs.theme || 'system',
            default_view_mode: prefs.default_view_mode || 'list',
            email_notifications: prefs.email_notifications ?? true,
        },
    });

    return (
        <main className="min-h-screen bg-slate-50 text-slate-900">
            <Head title="Account" />
            <AppNav title="Account" />
            <div className="mx-auto max-w-3xl space-y-6 px-6 py-8">
                <Flash />

                <section className="rounded-xl bg-white p-6 shadow-sm">
                    <h2 className="font-semibold">Profile</h2>
                    <form onSubmit={(e) => { e.preventDefault(); profile.patch('/account'); }} className="mt-4 space-y-4">
                        <label className="block text-sm font-medium">Name
                            <input required value={profile.data.name} onChange={(e) => profile.setData('name', e.target.value)} className={input} />
                        </label>
                        {profile.errors.name && <p className="text-sm text-red-600">{profile.errors.name}</p>}
                        <label className="block text-sm font-medium">Email
                            <input disabled value={account.email} className={`${input} bg-slate-50 text-slate-500`} />
                        </label>
                        <button disabled={profile.processing} className={button}>Save profile</button>
                    </form>
                </section>

                <section className="rounded-xl bg-white p-6 shadow-sm">
                    <h2 className="font-semibold">Preferences</h2>
                    <form onSubmit={(e) => { e.preventDefault(); preferences.patch('/account'); }} className="mt-4 space-y-4">
                        <label className="block text-sm font-medium">Theme
                            <select value={preferences.data.preferences.theme}
                                onChange={(e) => preferences.setData('preferences', { ...preferences.data.preferences, theme: e.target.value })}
                                className={input}>
                                <option value="system">System</option>
                                <option value="light">Light</option>
                                <option value="dark">Dark</option>
                            </select>
                        </label>
                        <label className="block text-sm font-medium">Default view
                            <select value={preferences.data.preferences.default_view_mode}
                                onChange={(e) => preferences.setData('preferences', { ...preferences.data.preferences, default_view_mode: e.target.value })}
                                className={input}>
                                <option value="list">List</option>
                                <option value="grid">Grid</option>
                            </select>
                        </label>
                        <label className="flex items-center gap-2 text-sm">
                            <input type="checkbox" checked={!!preferences.data.preferences.email_notifications}
                                onChange={(e) => preferences.setData('preferences', { ...preferences.data.preferences, email_notifications: e.target.checked })} />
                            Email notifications
                        </label>
                        <button disabled={preferences.processing} className={button}>Save preferences</button>
                    </form>
                </section>

                <section className="rounded-xl bg-white p-6 shadow-sm">
                    <h2 className="font-semibold">Change password</h2>
                    <form onSubmit={(e) => { e.preventDefault(); password.post('/account/password', { onSuccess: () => password.reset() }); }} className="mt-4 space-y-4">
                        <label className="block text-sm font-medium">Current password
                            <input type="password" required value={password.data.current_password}
                                onChange={(e) => password.setData('current_password', e.target.value)} className={input} />
                        </label>
                        {password.errors.current_password && <p className="text-sm text-red-600">{password.errors.current_password}</p>}
                        <label className="block text-sm font-medium">New password
                            <input type="password" required value={password.data.password}
                                onChange={(e) => password.setData('password', e.target.value)} className={input} />
                        </label>
                        {password.errors.password && <p className="text-sm text-red-600">{password.errors.password}</p>}
                        <label className="block text-sm font-medium">Confirm new password
                            <input type="password" required value={password.data.password_confirmation}
                                onChange={(e) => password.setData('password_confirmation', e.target.value)} className={input} />
                        </label>
                        <button disabled={password.processing} className={button}>Update password</button>
                    </form>
                </section>
            </div>
        </main>
    );
}
