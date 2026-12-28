<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\WorkspaceProvisioner;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    public function signup(Request $request, WorkspaceProvisioner $provisioner): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'confirmed', Password::min(8)],
        ]);

        $user = User::create($data);
        $org = $provisioner->provision($user);
        $token = $user->createToken('extension')->plainTextToken;

        return response()->json(['data' => [
            'user' => $this->userPayload($user),
            'organization' => $org,
            'access_token' => $token,
            'token_type' => 'Bearer',
        ]], 201);
    }

    public function signin(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);

        $user = User::where('email', $data['email'])->first();
        if (! $user || ! Hash::check($data['password'], $user->password)) {
            throw ValidationException::withMessages(['email' => ['Invalid email or password.']]);
        }

        $token = $user->createToken('extension')->plainTextToken;

        return response()->json(['data' => [
            'user' => $this->userPayload($user),
            'organization' => $user->organizations()->first(),
            'access_token' => $token,
            'token_type' => 'Bearer',
        ]]);
    }

    public function signout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()?->delete();
        return response()->json(['data' => ['signed_out' => true]]);
    }

    private function userPayload(User $user): array
    {
        return ['id' => $user->id, 'name' => $user->name, 'email' => $user->email];
    }
}
