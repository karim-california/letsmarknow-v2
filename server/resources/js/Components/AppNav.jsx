import { Link, router, usePage } from '@inertiajs/react';

const links = [
    ['/app', 'Dashboard'],
    ['/account', 'Account'],
    ['/team', 'Team'],
    ['/settings', 'Settings'],
    ['/billing', 'Billing'],
    ['/import-export', 'Import-Export'],
];

export default function AppNav({ title }) {
    const { auth } = usePage().props;
    const path = typeof window !== 'undefined' ? window.location.pathname : '';
    return (
        <header className="border-b bg-white">
            <div className="mx-auto flex max-w-5xl flex-wrap items-center justify-between gap-3 px-6 py-4">
                <div>
                    <h1 className="text-xl font-bold">{title}</h1>
                    <p className="text-sm text-slate-500">{auth.user?.email}</p>
                </div>
                <nav className="flex flex-wrap items-center gap-1 text-sm font-medium">
                    {links.map(([href, label]) => (
                        <Link key={href} href={href}
                            className={`rounded px-3 py-1.5 ${path === href ? 'bg-indigo-50 text-indigo-700' : 'text-slate-600 hover:bg-slate-50'}`}>
                            {label}
                        </Link>
                    ))}
                    <button onClick={() => router.post('/logout')}
                        className="ml-2 rounded border border-slate-300 px-3 py-1.5">Log out</button>
                </nav>
            </div>
        </header>
    );
}

export function Flash() {
    const { flash } = usePage().props;
    return flash?.success
        ? <p className="mb-4 rounded bg-green-50 px-4 py-2 text-sm text-green-800">{flash.success}</p>
        : null;
}
