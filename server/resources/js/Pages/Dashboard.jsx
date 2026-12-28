import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import { useState } from 'react';

function InlineCreate({ placeholder, fields, action, submitLabel }) {
    const form = useForm(fields);
    const [open, setOpen] = useState(false);
    if (!open) return <button onClick={() => setOpen(true)} className="text-sm font-medium text-indigo-600">+ {submitLabel}</button>;
    return (
        <form onSubmit={(e) => { e.preventDefault(); form.post(action, { onSuccess: () => { form.reset(); setOpen(false); } }); }} className="mt-2 flex flex-wrap gap-2">
            {Object.keys(fields).filter((k) => !k.endsWith('_id')).map((key) => (
                <input key={key} required={key !== 'title'} placeholder={placeholder[key] || key} value={form.data[key]}
                    onChange={(e) => form.setData(key, e.target.value)}
                    className="rounded border border-slate-300 px-2 py-1 text-sm" />
            ))}
            <button disabled={form.processing} className="rounded bg-indigo-600 px-3 py-1 text-sm font-medium text-white disabled:opacity-50">Save</button>
            <button type="button" onClick={() => setOpen(false)} className="text-sm text-slate-500">Cancel</button>
            {Object.values(form.errors).map((err) => <span key={err} className="w-full text-sm text-red-600">{err}</span>)}
        </form>
    );
}

export default function Dashboard({ organization, spaces, q = '' }) {
    const { auth, flash } = usePage().props;
    return (
        <main className="min-h-screen bg-slate-50 text-slate-900">
            <Head title="Dashboard" />
            <header className="border-b bg-white">
                <div className="mx-auto flex max-w-5xl items-center justify-between px-6 py-4">
                    <div>
                        <h1 className="text-xl font-bold">{organization?.name || 'Dashboard'}</h1>
                        <p className="text-sm text-slate-500">{auth.user?.email}</p>
                    </div>
                    <nav className="flex flex-wrap items-center gap-1 text-sm font-medium">
                        {[['/account', 'Account'], ['/team', 'Team'], ['/settings', 'Settings'], ['/billing', 'Billing'], ['/import-export', 'Import-Export']].map(([href, label]) => (
                            <Link key={href} href={href} className="rounded px-3 py-1.5 text-slate-600 hover:bg-slate-50">{label}</Link>
                        ))}
                        <button onClick={() => router.post('/logout')} className="ml-2 rounded border border-slate-300 px-4 py-2 text-sm font-medium">Log out</button>
                    </nav>
                </div>
            </header>
            <div className="mx-auto max-w-5xl px-6 py-8">
                {flash?.success && <p className="mb-4 rounded bg-green-50 px-4 py-2 text-sm text-green-800">{flash.success}</p>}
                <form method="get" action="/app" className="mb-6 flex flex-wrap items-center gap-2">
                    <input type="search" name="q" defaultValue={q} placeholder="Search saved links by title or URL"
                        className="w-72 rounded border border-slate-300 bg-white px-3 py-2 text-sm" />
                    <button type="submit" className="rounded bg-indigo-600 px-4 py-2 text-sm font-medium text-white">Search</button>
                    {q && <a href="/app" className="text-sm text-slate-500 hover:underline">Clear</a>}
                </form>
                <InlineCreate action="/app/spaces" submitLabel="New space" fields={{ name: '' }} placeholder={{ name: 'Space name' }} />
                {spaces.length === 0 && <p className="mt-6 text-slate-500">No spaces yet.</p>}
                {spaces.map((space) => (
                    <section key={space.id} className="mt-8">
                        <h2 className="text-lg font-semibold">{space.name}</h2>
                        <InlineCreate action="/app/collections" submitLabel="New collection"
                            fields={{ space_id: space.id, name: '' }} placeholder={{ name: 'Collection name' }} />
                        {(space.collections || []).map((collection) => (
                            <div key={collection.id} className="mt-4 rounded-xl bg-white p-5 shadow-sm">
                                <h3 className="font-semibold">{collection.name}</h3>
                                <div className="mt-2 flex flex-wrap gap-4">
                                    <InlineCreate action="/app/groups" submitLabel="New group"
                                        fields={{ collection_id: collection.id, name: '' }} placeholder={{ name: 'Group name' }} />
                                    <InlineCreate action="/app/items" submitLabel="Save link"
                                        fields={{ collection_id: collection.id, title: '', url: '' }}
                                        placeholder={{ title: 'Title (optional)', url: 'https://…' }} />
                                </div>
                                <ul className="mt-3 space-y-1">
                                    {(collection.items || []).filter((i) => !i.group_id).map((item) => (
                                        <li key={item.id}><a href={item.url} target="_blank" rel="noreferrer" className="text-indigo-700 hover:underline">{item.title}</a>
                                            <span className="ml-2 text-xs text-slate-400">{item.domain}</span></li>
                                    ))}
                                </ul>
                                {(collection.groups || []).map((group) => (
                                    <div key={group.id} className="mt-4 border-l-2 border-slate-200 pl-4">
                                        <h4 className="text-sm font-semibold">{group.name}</h4>
                                        <InlineCreate action="/app/items" submitLabel="Save link in group"
                                            fields={{ collection_id: collection.id, group_id: group.id, title: '', url: '' }}
                                            placeholder={{ title: 'Title (optional)', url: 'https://…' }} />
                                        <ul className="mt-2 space-y-1">
                                            {(group.items || []).map((item) => (
                                                <li key={item.id}><a href={item.url} target="_blank" rel="noreferrer" className="text-indigo-700 hover:underline">{item.title}</a></li>
                                            ))}
                                        </ul>
                                    </div>
                                ))}
                            </div>
                        ))}
                    </section>
                ))}
            </div>
        </main>
    );
}
