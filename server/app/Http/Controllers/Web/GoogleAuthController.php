<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Services\GoogleTokenVerifier;
use App\Services\GoogleUserResolver;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

class GoogleAuthController extends Controller
{
    public function store(Request $request, GoogleTokenVerifier $verifier, GoogleUserResolver $resolver): RedirectResponse
    {
        if (! config('services.google.client_id')) {
            return back()->withErrors(['google' => 'Google sign-in is not configured on this server.']);
        }

        $data = $request->validate(['id_token' => ['required', 'string']]);

        $claims = $verifier->verify($data['id_token']);
        if (! $claims) {
            return back()->withErrors(['google' => 'The Google ID token is invalid.']);
        }

        try {
            $user = $resolver->resolve($claims);
        } catch (ValidationException $e) {
            return back()->withErrors(['google' => collect($e->errors())->flatten()->first()]);
        }

        Auth::login($user);
        $request->session()->regenerate();

        return redirect('/app');
    }
}
