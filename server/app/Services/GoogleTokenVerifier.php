<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Verifies a Google ID token against Google's tokeninfo endpoint.
 * Returns the verified claims, or null when the token is invalid.
 * Callers must check config('services.google.client_id') first and
 * return 503 google_not_configured when it is missing.
 */
class GoogleTokenVerifier
{
    public function verify(string $idToken): ?array
    {
        $clientId = config('services.google.client_id');
        if (! $clientId || $idToken === '') {
            return null;
        }

        try {
            $response = Http::timeout(10)->get('https://oauth2.googleapis.com/tokeninfo', [
                'id_token' => $idToken,
            ]);
        } catch (Throwable) {
            return null;
        }

        if (! $response->successful()) {
            return null;
        }

        $claims = $response->json();
        if (! is_array($claims)) {
            return null;
        }

        $emailVerified = $claims['email_verified'] ?? null;
        $emailVerified = $emailVerified === true || $emailVerified === 'true';

        $valid = ($claims['aud'] ?? null) === $clientId
            && in_array($claims['iss'] ?? null, ['accounts.google.com', 'https://accounts.google.com'], true)
            && isset($claims['exp']) && (int) $claims['exp'] > now()->timestamp
            && $emailVerified
            && ! empty($claims['sub'])
            && ! empty($claims['email']);

        return $valid ? $claims : null;
    }
}
