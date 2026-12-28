import { Head, Link, useForm } from '@inertiajs/react';

export default function Login({ demoLogin = null }) {
    const form = useForm({
        email: demoLogin?.email ?? '',
        password: demoLogin?.password ?? '',
        remember: false,
    });
    const submit = (e) => { e.preventDefault(); form.post('/login'); };
    return (
        <main className="flex min-h-screen items-center justify-center bg-slate-50 px-4">
            <Head title="Log in" />
            <form onSubmit={submit} className="w-full max-w-sm rounded-xl bg-white p-8 shadow">
                <h1 className="text-2xl font-bold">Log in</h1>
                {demoLogin && (
                    <p className="mt-3 rounded bg-amber-50 px-3 py-2 text-sm text-amber-800">
                        Demo account prefilled for easy login. Change its password after login, or disable it with DEMO_USER_ENABLED=false before real users arrive.
                    </p>
                )}
                <label className="mt-6 block text-sm font-medium">Email
                    <input type="email" required value={form.data.email} onChange={(e) => form.setData('email', e.target.value)} className="mt-1 w-full rounded border border-slate-300 px-3 py-2" />
                </label>
                {form.errors.email && <p className="mt-1 text-sm text-red-600">{form.errors.email}</p>}
                <label className="mt-4 block text-sm font-medium">Password
                    <input type="password" required value={form.data.password} onChange={(e) => form.setData('password', e.target.value)} className="mt-1 w-full rounded border border-slate-300 px-3 py-2" />
                </label>
                {form.errors.password && <p className="mt-1 text-sm text-red-600">{form.errors.password}</p>}
                <label className="mt-4 flex items-center gap-2 text-sm">
                    <input type="checkbox" checked={form.data.remember} onChange={(e) => form.setData('remember', e.target.checked)} /> Remember me
                </label>
                <button disabled={form.processing} className="mt-6 w-full rounded bg-indigo-600 py-2.5 font-medium text-white disabled:opacity-50">Log in</button>
                <p className="mt-4 text-center text-sm text-slate-600">No account? <Link href="/signup" className="text-indigo-600">Sign up</Link></p>
            </form>
        </main>
    );
}
