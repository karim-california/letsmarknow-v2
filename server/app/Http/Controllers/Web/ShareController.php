<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Support\ShareContents;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Public share page. Unknown, revoked, private and expired slugs abort 404.
 * view_count increments when the page actually shows contents.
 */
class ShareController extends Controller
{
    public function show(Request $request, string $slug): Response
    {
        $share = ShareContents::findActiveOrFail($slug);
        $needsPassword = ! ShareContents::isUnlocked($request, $share);
        $contents = null;

        if (! $needsPassword) {
            $contents = ShareContents::contents($share);
            $share->increment('view_count');
        }

        return Inertia::render('Share/View', [
            'share' => ShareContents::metadata($share->fresh()),
            'contents' => $contents,
            'needs_password' => $needsPassword,
            'error' => $request->session()->get('share_error'),
        ]);
    }

    public function unlock(Request $request, string $slug): RedirectResponse
    {
        $share = ShareContents::findActiveOrFail($slug);
        $data = $request->validate(['password' => ['required', 'string', 'max:255']]);

        if ($share->password_hash && ! Hash::check($data['password'], $share->password_hash)) {
            return back()
                ->with('share_error', 'Incorrect password.')
                ->withErrors(['password' => 'Incorrect password.']);
        }

        $request->session()->put(ShareContents::sessionKey($share), true);

        return redirect('/share/'.$share->slug);
    }
}
