import { Head, useForm } from '@inertiajs/react';
import { useState } from 'react';

function trackClick(slug, itemId) {
    // Best-effort click counter; never blocks opening the link.
    fetch(`/api/v1/public/shares/${slug}/click`, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
        body: JSON.stringify({ item_id: itemId }),
        keepalive: true,
    }).catch(() => {});
}

async function copyText(text) {
    if (navigator.clipboard?.writeText) {
        await navigator.clipboard.writeText(text);
        return;
    }
    const textarea = document.createElement('textarea');
    textarea.value = text;
    document.body.appendChild(textarea);
    textarea.select();
    document.execCommand('copy');
    textarea.remove();
}

function ItemRow({ item, share }) {
    const [copied, setCopied] = useState(false);
    const copy = async () => {
        await copyText(item.url);
        setCopied(true);
        setTimeout(() => setCopied(false), 2000);
    };
    return (
        <li className="flex items-start justify-between gap-3 rounded-lg border border-slate-200 bg-white px-4 py-3">
            <div className="min-w-0">
                <a
                    href={item.url}
                    target="_blank"
                    rel="noreferrer noopener"
                    onClick={() => trackClick(share.slug, item.id)}
                    className="font-medium text-indigo-700 hover:underline"
                >
                    {item.title || item.url}
                </a>
                <p className="truncate text-sm text-slate-500">{item.domain || item.url}</p>
                {item.description && <p className="mt-1 text-sm text-slate-600">{item.description}</p>}
            </div>
            {share.allow_copy && (
                <button
                    type="button"
                    onClick={copy}
                    className="shrink-0 rounded border border-slate-300 px-3 py-1.5 text-sm font-medium text-slate-700 hover:bg-slate-50"
                >
                    {copied ? 'Copied' : 'Copy'}
                </button>
            )}
        </li>
    );
}

function GroupBlock({ group, share }) {
    return (
        <section className="mt-6">
            <h3 className="text-base font-semibold text-slate-800">{group.name}</h3>
            {group.items?.length ? (
                <ul className="mt-3 space-y-2">
                    {group.items.map((item) => (
                        <ItemRow key={item.id} item={item} share={share} />
                    ))}
                </ul>
            ) : (
                <p className="mt-2 text-sm text-slate-500">No links in this group yet.</p>
            )}
        </section>
    );
}

function CollectionBlock({ collection, share }) {
    return (
        <section className="mt-8">
            <h2 className="text-xl font-bold text-slate-900">{collection.name}</h2>
            {collection.description && <p className="mt-1 text-slate-600">{collection.description}</p>}
            {collection.items?.length > 0 && (
                <ul className="mt-3 space-y-2">
                    {collection.items.map((item) => (
                        <ItemRow key={item.id} item={item} share={share} />
                    ))}
                </ul>
            )}
            {(collection.groups || []).map((group) => (
                <GroupBlock key={group.id} group={group} share={share} />
            ))}
            {!collection.items?.length && !collection.groups?.length && (
                <p className="mt-2 text-sm text-slate-500">No links in this collection yet.</p>
            )}
        </section>
    );
}

export default function View({ share, contents, needs_password, error }) {
    const form = useForm({ password: '' });
    const [copiedAll, setCopiedAll] = useState(false);

    const submit = (e) => {
        e.preventDefault();
        form.post(`/share/${share.slug}/unlock`, { onFinish: () => form.reset('password') });
    };

    const copyAll = async () => {
        await copyText((contents?.items || []).map((item) => item.url).join('\n'));
        setCopiedAll(true);
        setTimeout(() => setCopiedAll(false), 2000);
    };

    const isEmpty =
        contents &&
        !contents.spaces?.length &&
        !contents.collections?.length &&
        !contents.groups?.length &&
        !contents.items?.length;

    return (
        <main className="min-h-screen bg-slate-50 text-slate-900">
            <Head title={share.title || 'Shared links'} />
            <div className="mx-auto max-w-3xl px-6 py-14">
                <p className="text-sm font-semibold uppercase tracking-wide text-indigo-600">LetsMarkNow</p>
                <h1 className="mt-3 text-3xl font-bold">{share.title || contents?.target?.name || 'Shared links'}</h1>
                <p className="mt-2 text-sm capitalize text-slate-500">
                    Shared {share.target_type}
                    {share.expires_at && <> · expires {new Date(share.expires_at).toLocaleDateString()}</>}
                </p>

                {needs_password ? (
                    <form onSubmit={submit} className="mt-10 max-w-sm rounded-xl bg-white p-8 shadow">
                        <h2 className="text-xl font-bold">Password required</h2>
                        <p className="mt-2 text-sm text-slate-600">This share is password protected.</p>
                        <label className="mt-5 block text-sm font-medium">
                            Password
                            <input
                                type="password"
                                required
                                autoFocus
                                value={form.data.password}
                                onChange={(e) => form.setData('password', e.target.value)}
                                className="mt-1 w-full rounded border border-slate-300 px-3 py-2"
                            />
                        </label>
                        {(error || form.errors.password) && (
                            <p className="mt-2 text-sm text-red-600">{error || form.errors.password}</p>
                        )}
                        <button
                            disabled={form.processing}
                            className="mt-5 w-full rounded bg-indigo-600 py-2.5 font-medium text-white disabled:opacity-50"
                        >
                            Unlock
                        </button>
                    </form>
                ) : (
                    <>
                        {share.allow_copy && contents?.items?.length > 0 && (
                            <button
                                type="button"
                                onClick={copyAll}
                                className="mt-6 rounded border border-slate-300 bg-white px-4 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50"
                            >
                                {copiedAll ? 'Copied all links' : 'Copy all links'}
                            </button>
                        )}

                        {isEmpty && <p className="mt-10 text-slate-600">Nothing has been shared here yet.</p>}

                        {(contents?.spaces || []).map((space) => (
                            <section key={space.id} className="mt-4">
                                {space.description && <p className="mt-2 text-slate-600">{space.description}</p>}
                                {(space.collections || []).map((collection) => (
                                    <CollectionBlock key={collection.id} collection={collection} share={share} />
                                ))}
                                {!space.collections?.length && (
                                    <p className="mt-6 text-slate-600">No collections in this space yet.</p>
                                )}
                            </section>
                        ))}
                        {(contents?.collections || []).map((collection) => (
                            <CollectionBlock key={collection.id} collection={collection} share={share} />
                        ))}
                        {(contents?.groups || []).map((group) => (
                            <GroupBlock key={group.id} group={group} share={share} />
                        ))}
                    </>
                )}
            </div>
        </main>
    );
}
