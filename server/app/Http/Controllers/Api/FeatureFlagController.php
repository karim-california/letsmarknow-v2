<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\FeatureFlag;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class FeatureFlagController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $flags = FeatureFlag::orderBy('key')->get()
            ->map(fn (FeatureFlag $flag) => [
                'key' => $flag->key,
                'name' => $flag->name,
                'description' => $flag->description,
                'enabled' => (bool) $flag->enabled,
                'rollout_percentage' => (int) $flag->rollout_percentage,
                'value' => $this->evaluate($flag, $request->user()),
            ]);

        return response()->json(['data' => $flags]);
    }

    public function evaluateKeys(Request $request): JsonResponse
    {
        $data = $request->validate([
            'keys' => ['required', 'array', 'min:1'],
            'keys.*' => ['string', 'max:255'],
        ]);

        $flags = FeatureFlag::whereIn('key', $data['keys'])->get()->keyBy('key');
        $result = [];
        foreach ($data['keys'] as $key) {
            $flag = $flags->get($key);
            $result[$key] = $flag ? $this->evaluate($flag, $request->user()) : false;
        }

        return response()->json(['data' => $result]);
    }

    /**
     * Deterministic evaluation: same user + flag always gives the same answer.
     * Disabled flags are off for everyone; explicit deny rules win, then
     * explicit allow rules, then a stable hash bucket vs rollout percentage.
     */
    private function evaluate(FeatureFlag $flag, User $user): bool
    {
        if (! $flag->enabled) {
            return false;
        }

        $rules = $flag->rules ?? [];
        $email = strtolower($user->email);
        $lower = fn ($values) => array_map(fn ($v) => strtolower((string) $v), (array) ($values ?? []));

        if (in_array($email, $lower($rules['deny_emails'] ?? null), true)
            || in_array($user->id, (array) ($rules['deny_user_ids'] ?? []), true)) {
            return false;
        }
        if (in_array($email, $lower($rules['allow_emails'] ?? null), true)
            || in_array($user->id, (array) ($rules['allow_user_ids'] ?? []), true)) {
            return true;
        }

        $rollout = max(0, min(100, (int) $flag->rollout_percentage));
        if ($rollout >= 100) {
            return true;
        }
        if ($rollout <= 0) {
            return false;
        }

        $bucket = (int) (hexdec(substr(hash('sha256', $flag->key.':'.$user->id), 0, 8)) % 100);

        return $bucket < $rollout;
    }
}
