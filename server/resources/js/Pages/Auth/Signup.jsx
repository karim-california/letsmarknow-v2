import { Head, Link, useForm } from '@inertiajs/react';

export default function Signup() {
    const form = useForm({ name: '', email: '', password: '', password_confirmation: '' });
    const submit = (e) => { e.preventDefault(); form.post('/signup'); };
    const field = (label, key, type = 'text') => (
        <label className="mt-4 block text-sm font-medium">{label}
            <input type={type} required value={form.data[key]} onChange={(e) => form.setData(key, e.target.value)} className="mt-1 w-full rounded border border-slate-300 px-3 py-2" />
            {form.errors[key] && <span className="mt-1 block text-sm text-red-600">{form.errors[key]}</span>}
        </label>
    );
    return (
        <main className="flex min-h-screen items-center justify-center bg-slate-50 px-4">
            <Head title="Sign up" />
            <form onSubmit={submit} className="w-full max-w-sm rounded-xl bg-white p-8 shadow">
                <h1 className="text-2xl font-bold">Create account</h1>
                {field('Name', 'name')}
                {field('Email', 'email', 'email')}
                {field('Password', 'password', 'password')}
                {field('Confirm password', 'password_confirmation', 'password')}
                <button disabled={form.processing} className="mt-6 w-full rounded bg-indigo-600 py-2.5 font-medium text-white disabled:opacity-50">Sign up</button>
                <p className="mt-4 text-center text-sm text-slate-600">Already have an account? <Link href="/login" className="text-indigo-600">Log in</Link></p>
            </form>
        </main>
    );
}
