<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Services\InviteAcceptor;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class InviteController extends Controller
{
    public function __construct(private InviteAcceptor $acceptor) {}

    public function show(Request $request, string $token): Response
    {
        $invite = $this->acceptor->findByToken($token);

        $state = 'invalid';
        if ($invite) {
            $state = $invite->accepted_at
                ? 'used'
                : ($invite->expires_at && $invite->expires_at->isPast() ? 'expired' : 'pending');
        }

        return Inertia::render('Invite', [
            'token' => $token,
            'state' => $state,
            'organization' => $invite?->organization
                ? ['id' => $invite->organization->id, 'name' => $invite->organization->name]
                : null,
            'email' => $invite?->email,
            'role' => $invite?->role,
            'expires_at' => $invite?->expires_at?->toIso8601String(),
            'email_matches' => $invite && $request->user()
                ? strtolower($invite->email) === strtolower($request->user()->email)
                : null,
        ]);
    }

    public function accept(Request $request, string $token): RedirectResponse
    {
        try {
            $org = $this->acceptor->accept($request->user(), $token);
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return redirect('/app')->with('success', "You joined {$org->name}.");
    }
}
