import { Head, Link, usePage } from '@inertiajs/react';

export default function Landing() {
    const { auth } = usePage().props;
    return (
        <main className="min-h-screen bg-slate-50 text-slate-900">
            <Head title="Save and organize your tabs" />
            <div className="mx-auto max-w-4xl px-6 py-20">
                <p className="text-sm font-semibold uppercase tracking-wide text-indigo-600">LetsMarkNow</p>
                <h1 className="mt-4 text-4xl font-bold">Save and organize your tabs.</h1>
                <p className="mt-4 max-w-2xl text-lg text-slate-600">
                    Workspaces, spaces, collections and groups for the links you actually want to find again.
                    The Chrome extension saves; this site is your account and dashboard.
                </p>
                <div className="mt-8 flex gap-3">
                    {auth.user ? (
                        <Link href="/app" className="rounded bg-indigo-600 px-5 py-3 font-medium text-white">Open dashboard</Link>
                    ) : (
                        <>
                            <Link href="/signup" className="rounded bg-indigo-600 px-5 py-3 font-medium text-white">Create account</Link>
                            <Link href="/login" className="rounded border border-slate-300 bg-white px-5 py-3 font-medium">Log in</Link>
                        </>
                    )}
                </div>
            </div>
        </main>
    );
}
