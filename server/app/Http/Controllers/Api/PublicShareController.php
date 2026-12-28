<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\ShareContents;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

/**
 * Public (unauthenticated) share access. Revoked, private, expired and
 * unknown slugs are all 404. view_count increments only when contents are
 * actually served (contents fetch / successful unlock), never on metadata.
 */
class PublicShareController extends Controller
{
    public function show(string $slug): JsonResponse
    {
        $share = ShareContents::findActiveOrFail($slug);

        return response()->json(['data' => ShareContents::metadata($share)]);
    }

    public function unlock(Request $request, string $slug): JsonResponse
    {
        $share = ShareContents::findActiveOrFail($slug);
        $data = $request->validate(['password' => ['nullable', 'string', 'max:255']]);

        if ($share->password_hash
            && ! Hash::check((string) ($data['password'] ?? ''), $share->password_hash)) {
            return response()->json([
                'message' => 'Incorrect password.',
                'needs_password' => true,
            ], 403);
        }

        if ($request->hasSession()) {
            $request->session()->put(ShareContents::sessionKey($share), true);
        }
        $share->increment('view_count');

        return response()->json(['data' => [
            'share' => ShareContents::metadata($share->fresh()),
            'contents' => ShareContents::contents($share),
        ]]);
    }

    public function contents(Request $request, string $slug): JsonResponse
    {
        $share = ShareContents::findActiveOrFail($slug);

        if (! ShareContents::isUnlocked($request, $share)) {
            return response()->json([
                'message' => 'This share is password protected.',
                'needs_password' => true,
            ], 403);
        }

        $share->increment('view_count');

        return response()->json(['data' => [
            'share' => ShareContents::metadata($share->fresh()),
            'contents' => ShareContents::contents($share),
        ]]);
    }

    public function click(Request $request, string $slug): JsonResponse
    {
        $share = ShareContents::findActiveOrFail($slug);
        $data = $request->validate(['item_id' => ['required', 'uuid']]);

        if (! ShareContents::isUnlocked($request, $share)) {
            return response()->json([
                'message' => 'This share is password protected.',
                'needs_password' => true,
            ], 403);
        }

        abort_if(
            ! in_array($data['item_id'], ShareContents::itemIds($share), true),
            404,
            'Item not found in this share.'
        );

        $share->increment('click_count');

        return response()->json(['data' => [
            'item_id' => $data['item_id'],
            'click_count' => (int) $share->fresh()->click_count,
        ]]);
    }
}
