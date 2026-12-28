import { Head, useForm } from '@inertiajs/react';
import AppNav, { Flash } from '../Components/AppNav';

const input = 'mt-1 w-full rounded border border-slate-300 px-3 py-2';

export default function Settings({ account }) {
    const prefs = account.preferences || {};
    const form = useForm({
        preferences: {
            theme: prefs.theme || 'system',
            default_view_mode: prefs.default_view_mode || 'list',
            compact_mode: prefs.compact_mode ?? false,
            email_notifications: prefs.email_notifications ?? true,
            weekly_digest: prefs.weekly_digest ?? false,
        },
    });
    const set = (key, value) => form.setData('preferences', { ...form.data.preferences, [key]: value });

    return (
        <main className="min-h-screen bg-slate-50 text-slate-900">
            <Head title="Settings" />
            <AppNav title="Settings" />
            <div className="mx-auto max-w-3xl px-6 py-8">
                <Flash />
                <section className="rounded-xl bg-white p-6 shadow-sm">
                    <h2 className="font-semibold">Preferences</h2>
                    <p className="mt-1 text-sm text-slate-500">These settings are saved to your account and shared with the extension.</p>
                    <form onSubmit={(e) => { e.preventDefault(); form.patch('/settings'); }} className="mt-4 space-y-4">
                        <label className="block text-sm font-medium">Theme
                            <select value={form.data.preferences.theme} onChange={(e) => set('theme', e.target.value)} className={input}>
                                <option value="system">System</option>
                                <option value="light">Light</option>
                                <option value="dark">Dark</option>
                            </select>
                        </label>
                        <label className="block text-sm font-medium">Default view
                            <select value={form.data.preferences.default_view_mode} onChange={(e) => set('default_view_mode', e.target.value)} className={input}>
                                <option value="list">List</option>
                                <option value="grid">Grid</option>
                            </select>
                        </label>
                        {[
                            ['compact_mode', 'Compact mode'],
                            ['email_notifications', 'Email notifications'],
                            ['weekly_digest', 'Weekly digest email'],
                        ].map(([key, label]) => (
                            <label key={key} className="flex items-center gap-2 text-sm">
                                <input type="checkbox" checked={!!form.data.preferences[key]} onChange={(e) => set(key, e.target.checked)} />
                                {label}
                            </label>
                        ))}
                        <button disabled={form.processing}
                            className="rounded bg-indigo-600 px-4 py-2 text-sm font-medium text-white disabled:opacity-50">
                            Save settings
                        </button>
                    </form>
                </section>
            </div>
        </main>
    );
}
