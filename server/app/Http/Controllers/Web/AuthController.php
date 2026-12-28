<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\WorkspaceProvisioner;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Inertia\Response;

class AuthController extends Controller
{
    public function showLogin(): Response
    {
        // Prefill the default demo account for easy first login while it is
        // enabled (DEMO_USER_ENABLED). Null = blank form, no note shown.
        $demoLogin = config('demo.enabled', true)
            ? ['email' => (string) config('demo.email'), 'password' => (string) config('demo.password')]
            : null;

        return Inertia::render('Auth/Login', ['demoLogin' => $demoLogin]);
    }

    public function login(Request $request): RedirectResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);
        if (! Auth::attempt($credentials, $request->boolean('remember'))) {
            return back()->withErrors(['email' => 'Invalid email or password.'])->onlyInput('email');
        }
        $request->session()->regenerate();
        return redirect()->intended('/app');
    }

    public function showSignup(): Response
    {
        return Inertia::render('Auth/Signup');
    }

    public function signup(Request $request, WorkspaceProvisioner $provisioner): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'confirmed', Password::min(8)],
        ]);
        $user = User::create($data);
        $provisioner->provision($user);
        Auth::login($user);
        $request->session()->regenerate();
        return redirect('/app');
    }

    public function logout(Request $request): RedirectResponse
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        return redirect('/');
    }
}
