<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class AccountController extends Controller
{
    public function show(Request $request): Response
    {
        return Inertia::render('Account', ['account' => $this->payload($request)]);
    }

    public function settings(Request $request): Response
    {
        return Inertia::render('Settings', ['account' => $this->payload($request)]);
    }

    public function update(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:255'],
            'preferences' => ['sometimes', 'array'],
        ]);

        $user = $request->user();
        if (array_key_exists('name', $data)) {
            $user->name = $data['name'];
        }
        if (array_key_exists('preferences', $data)) {
            $user->preferences = array_replace_recursive($user->preferences ?? [], $data['preferences']);
        }
        $user->save();

        return back()->with('success', 'Account updated.');
    }

    public function updateSettings(Request $request): RedirectResponse
    {
        $data = $request->validate(['preferences' => ['required', 'array']]);
        $user = $request->user();
        $user->preferences = array_replace_recursive($user->preferences ?? [], $data['preferences']);
        $user->save();

        return back()->with('success', 'Settings saved.');
    }

    public function updatePassword(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'current_password' => ['required', 'string'],
            'password' => ['required', 'confirmed', Password::min(8)],
        ]);

        $user = $request->user();
        if (! $user->password || ! Hash::check($data['current_password'], $user->password)) {
            throw ValidationException::withMessages([
                'current_password' => ['The current password is incorrect.'],
            ]);
        }

        $user->update(['password' => Hash::make($data['password'])]);

        return back()->with('success', 'Password updated.');
    }

    private function payload(Request $request): array
    {
        $user = $request->user();

        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'preferences' => $user->preferences ?? (object) [],
        ];
    }
}
