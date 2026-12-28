import { Head, Link, router, usePage } from '@inertiajs/react';

export default function Invite({ token, state, organization, email, role, expires_at, email_matches }) {
    const { auth, errors } = usePage().props;
    const messages = {
        invalid: 'This invite link is invalid.',
        used: 'This invite has already been used.',
        expired: 'This invite has expired. Ask an admin to send a new one.',
    };

    return (
        <main className="flex min-h-screen items-center justify-center bg-slate-50 px-4 text-slate-900">
            <Head title="Organization invite" />
            <section className="w-full max-w-md rounded-xl bg-white p-8 shadow">
                <h1 className="text-2xl font-bold">Organization invite</h1>

                {state !== 'pending' ? (
                    <p className="mt-4 text-slate-600">{messages[state] || messages.invalid}</p>
                ) : (
                    <>
                        <p className="mt-4 text-slate-600">
                            You have been invited to join <strong>{organization?.name}</strong> as a{' '}
                            <strong>{role}</strong>. This invite is for <strong>{email}</strong>
                            {expires_at ? ` and expires on ${new Date(expires_at).toLocaleDateString()}` : ''}.
                        </p>

                        {errors?.token && <p className="mt-3 rounded bg-red-50 px-3 py-2 text-sm text-red-700">{errors.token}</p>}

                        {!auth.user ? (
                            <>
                                <p className="mt-4 text-sm text-slate-600">
                                    Log in or create an account with <strong>{email}</strong>, then open this link again to accept.
                                </p>
                                <div className="mt-5 flex gap-2">
                                    <Link href="/login" className="rounded bg-indigo-600 px-4 py-2 text-sm font-medium text-white">Log in</Link>
                                    <Link href="/signup" className="rounded border border-slate-300 px-4 py-2 text-sm font-medium">Sign up</Link>
                                </div>
                            </>
                        ) : email_matches === false ? (
                            <p className="mt-4 rounded bg-amber-50 px-3 py-2 text-sm text-amber-800">
                                You are logged in as {auth.user.email}, but this invite is for {email}.
                                Log in with that email address to accept it.
                            </p>
                        ) : (
                            <button onClick={() => router.post(`/invite/${token}/accept`)}
                                className="mt-5 rounded bg-indigo-600 px-4 py-2 text-sm font-medium text-white">
                                Accept invite and join {organization?.name}
                            </button>
                        )}
                    </>
                )}
            </section>
        </main>
    );
}
