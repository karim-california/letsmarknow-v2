<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\GoogleTokenVerifier;
use App\Services\GoogleUserResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class GoogleAuthController extends Controller
{
    public function store(Request $request, GoogleTokenVerifier $verifier, GoogleUserResolver $resolver): JsonResponse
    {
        if (! config('services.google.client_id')) {
            return response()->json([
                'error' => 'google_not_configured',
                'message' => 'Google sign-in is not configured on this server.',
            ], 503);
        }

        $data = $request->validate(['id_token' => ['required', 'string']]);

        $claims = $verifier->verify($data['id_token']);
        if (! $claims) {
            throw ValidationException::withMessages(['id_token' => ['The Google ID token is invalid.']]);
        }

        $user = $resolver->resolve($claims);
        $token = $user->createToken('extension')->plainTextToken;

        // Same shape as POST /v1/auth/signin.
        return response()->json(['data' => [
            'user' => ['id' => $user->id, 'name' => $user->name, 'email' => $user->email],
            'organization' => $user->organizations()->first(),
            'access_token' => $token,
            'token_type' => 'Bearer',
        ]]);
    }
}
