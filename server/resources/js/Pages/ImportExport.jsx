import { Head, Link, useForm, usePage } from '@inertiajs/react';

function Counts({ counts }) {
    if (!counts) return null;
    const rows = [
        ['Spaces', counts.spaces],
        ['Collections', counts.collections],
        ['Groups', counts.groups],
        ['Items', counts.items],
        ['Tags', counts.tags],
    ];
    return (
        <dl className="mt-3 grid grid-cols-2 gap-2 sm:grid-cols-5">
            {rows.map(([label, value]) => (
                <div key={label} className="rounded bg-slate-50 px-3 py-2 text-center">
                    <dt className="text-xs uppercase tracking-wide text-slate-500">{label}</dt>
                    <dd className="text-lg font-semibold">{value ?? 0}</dd>
                </div>
            ))}
        </dl>
    );
}

function Structure({ structure }) {
    const spaces = structure?.spaces || [];
    if (spaces.length === 0) return null;
    return (
        <ul className="mt-4 space-y-3 text-sm">
            {spaces.map((space, i) => (
                <li key={i}>
                    {space.name && <p className="font-semibold">{space.name}</p>}
                    <ul className={space.name ? 'ml-4 mt-1 space-y-2' : 'space-y-2'}>
                        {(space.collections || []).map((collection) => (
                            <li key={collection.name}>
                                <span className="font-medium">{collection.name}</span>
                                <span className="ml-2 text-slate-500">{collection.items} item(s)</span>
                                {(collection.groups || []).length > 0 && (
                                    <ul className="ml-4 mt-1 space-y-1 text-slate-600">
                                        {collection.groups.map((group) => (
                                            <li key={group.name}>
                                                {group.name}
                                                <span className="ml-2 text-slate-400">{group.items} item(s)</span>
                                            </li>
                                        ))}
                                    </ul>
                                )}
                            </li>
                        ))}
                        {space.loose_items > 0 && (
                            <li className="text-slate-600">{space.loose_items} loose item(s)</li>
                        )}
                    </ul>
                </li>
            ))}
        </ul>
    );
}

export default function ImportExport({ organization, spaces, preview, result }) {
    const { flash, errors } = usePage().props;

    const previewForm = useForm({ file: null, format: 'auto' });
    const commitForm = useForm({ space_id: '', dedupe: true });

    const submitPreview = (e) => {
        e.preventDefault();
        previewForm.post('/import-export/preview', { forceFormData: true });
    };

    const submitCommit = (e) => {
        e.preventDefault();
        commitForm
            .transform((data) => ({ ...data, space_id: data.space_id || null }))
            .post('/import-export/commit');
    };

    return (
        <main className="min-h-screen bg-slate-50 text-slate-900">
            <Head title="Import / Export" />
            <header className="border-b bg-white">
                <div className="mx-auto flex max-w-5xl items-center justify-between px-6 py-4">
                    <div>
                        <h1 className="text-xl font-bold">Import / Export</h1>
                        <p className="text-sm text-slate-500">{organization?.name}</p>
                    </div>
                    <Link href="/app" className="rounded border border-slate-300 px-4 py-2 text-sm font-medium">
                        Back to dashboard
                    </Link>
                </div>
            </header>

            <div className="mx-auto max-w-5xl space-y-6 px-6 py-8">
                {flash?.success && (
                    <p className="rounded bg-green-50 px-4 py-2 text-sm text-green-800">{flash.success}</p>
                )}
                {Object.values(errors || {}).map((err) => (
                    <p key={err} className="rounded bg-red-50 px-4 py-2 text-sm text-red-700">{err}</p>
                ))}

                <section className="rounded-xl bg-white p-5 shadow-sm">
                    <h2 className="font-semibold">Import</h2>
                    <p className="mt-1 text-sm text-slate-500">
                        Browser bookmarks (Netscape HTML), a LetsMarkNow JSON export, a Toby JSON export,
                        or CSV with header <code>title,url,collection,group,description,tags</code>.
                        Preview first — nothing is created until you import.
                    </p>
                    <form onSubmit={submitPreview} className="mt-4 flex flex-wrap items-center gap-3">
                        <input
                            type="file"
                            accept=".json,.html,.htm,.csv"
                            onChange={(e) => previewForm.setData('file', e.target.files[0] || null)}
                            className="text-sm"
                        />
                        <select
                            value={previewForm.data.format}
                            onChange={(e) => previewForm.setData('format', e.target.value)}
                            className="rounded border border-slate-300 px-2 py-1 text-sm"
                        >
                            <option value="auto">Auto-detect format</option>
                            <option value="json">LetsMarkNow JSON</option>
                            <option value="toby">Toby JSON</option>
                            <option value="html">Bookmarks HTML</option>
                            <option value="csv">CSV</option>
                        </select>
                        <button
                            disabled={previewForm.processing || !previewForm.data.file}
                            className="rounded bg-indigo-600 px-4 py-2 text-sm font-medium text-white disabled:opacity-50"
                        >
                            Preview
                        </button>
                    </form>

                    {preview && (
                        <div className="mt-5 border-t border-slate-100 pt-4">
                            <p className="text-sm">
                                <span className="font-medium">{preview.filename}</span>
                                <span className="ml-2 text-slate-500">detected format: {preview.format}</span>
                                {preview.counts?.invalid_items > 0 && (
                                    <span className="ml-2 text-amber-700">
                                        {preview.counts.invalid_items} entr(ies) without a usable URL will be skipped
                                    </span>
                                )}
                            </p>
                            <Counts counts={preview.counts} />
                            <Structure structure={preview.structure} />

                            <form onSubmit={submitCommit} className="mt-5 flex flex-wrap items-center gap-3">
                                <label className="text-sm">
                                    Import into{' '}
                                    <select
                                        value={commitForm.data.space_id}
                                        onChange={(e) => commitForm.setData('space_id', e.target.value)}
                                        className="rounded border border-slate-300 px-2 py-1 text-sm"
                                    >
                                        <option value="">New “Imported” space</option>
                                        {(spaces || []).map((space) => (
                                            <option key={space.id} value={space.id}>{space.name}</option>
                                        ))}
                                    </select>
                                </label>
                                <label className="flex items-center gap-2 text-sm">
                                    <input
                                        type="checkbox"
                                        checked={commitForm.data.dedupe}
                                        onChange={(e) => commitForm.setData('dedupe', e.target.checked)}
                                    />
                                    Skip URLs already saved
                                </label>
                                <button
                                    disabled={commitForm.processing}
                                    className="rounded bg-indigo-600 px-4 py-2 text-sm font-medium text-white disabled:opacity-50"
                                >
                                    Import now
                                </button>
                            </form>
                        </div>
                    )}

                    {result && (
                        <div className="mt-5 border-t border-slate-100 pt-4 text-sm">
                            <p className="font-medium">Last import into “{result.space_name}”</p>
                            <Counts counts={result.created} />
                            <p className="mt-2 text-slate-500">
                                Skipped: {result.skipped?.items ?? 0} duplicate(s)
                                {result.skipped?.invalid_items > 0 &&
                                    `, ${result.skipped.invalid_items} invalid entr(ies)`}
                                .
                            </p>
                        </div>
                    )}
                </section>

                <section className="rounded-xl bg-white p-5 shadow-sm">
                    <h2 className="font-semibold">Export</h2>
                    <p className="mt-1 text-sm text-slate-500">
                        Download everything in this organization — spaces, collections, groups, items and tags.
                        JSON re-imports here; HTML imports into any browser; Markdown is for reading.
                    </p>
                    <div className="mt-4 flex flex-wrap gap-3">
                        <a href="/import-export/download?format=json"
                            className="rounded bg-indigo-600 px-4 py-2 text-sm font-medium text-white">
                            Download JSON
                        </a>
                        <a href="/import-export/download?format=html"
                            className="rounded border border-slate-300 px-4 py-2 text-sm font-medium">
                            Download bookmarks HTML
                        </a>
                        <a href="/import-export/download?format=markdown"
                            className="rounded border border-slate-300 px-4 py-2 text-sm font-medium">
                            Download Markdown
                        </a>
                    </div>
                </section>
            </div>
        </main>
    );
}
