<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Finds or creates the local user for verified Google claims. */
class GoogleUserResolver
{
    public function __construct(private WorkspaceProvisioner $provisioner) {}

    /** @throws ValidationException when the Google account conflicts with an existing link. */
    public function resolve(array $claims): User
    {
        $googleId = (string) $claims['sub'];
        $email = strtolower(trim((string) $claims['email']));

        $user = User::where('google_id', $googleId)->first()
            ?? User::whereRaw('lower(email) = ?', [$email])->first();

        if ($user) {
            if ($user->google_id && $user->google_id !== $googleId) {
                throw ValidationException::withMessages([
                    'id_token' => ['This email is already linked to a different Google account.'],
                ]);
            }
            if (! $user->google_id) {
                $user->google_id = $googleId;
            }
            $user->email_verified_at ??= now();
            $user->save();
            if ($user->organizations()->doesntExist()) {
                $this->provisioner->provision($user);
            }

            return $user;
        }

        $user = User::create([
            'name' => trim((string) ($claims['name'] ?? '')) ?: Str::before($email, '@'),
            'email' => $email,
            // Random unusable password: this account signs in with Google.
            'password' => Hash::make(Str::random(64)),
            'google_id' => $googleId,
        ]);
        $user->forceFill(['email_verified_at' => now()])->save();
        $this->provisioner->provision($user);

        return $user;
    }
}
