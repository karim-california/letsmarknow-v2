<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\ScopesToOrganization;
use App\Http\Controllers\Controller;
use App\Models\BugReport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class BugReportController extends Controller
{
    use ScopesToOrganization;

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'session_id' => ['nullable', 'string', 'max:255'],
            'title' => ['nullable', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'payload' => ['nullable', 'array'],
            'screenshots' => ['nullable', 'array'],
            'organization_id' => ['nullable', 'uuid'],
        ]);

        $organizationId = $data['organization_id'] ?? null;
        if ($organizationId) {
            $this->assertMember($request, $organizationId);
        }

        $attributes = [
            'organization_id' => $organizationId,
            'title' => $data['title'] ?? null,
            'description' => $data['description'] ?? null,
            'payload' => $data['payload'] ?? null,
            'screenshots' => $data['screenshots'] ?? null,
        ];

        if (! empty($data['session_id'])) {
            // One report per user + recording session: resubmits update it.
            $report = BugReport::updateOrCreate(
                ['user_id' => $request->user()->id, 'session_id' => $data['session_id']],
                $attributes,
            );
        } else {
            $report = BugReport::create($attributes + [
                'user_id' => $request->user()->id,
                'session_id' => null,
                'status' => 'open',
            ]);
        }

        return response()->json(['data' => $report->fresh()], $report->wasRecentlyCreated ? 201 : 200);
    }

    public function index(Request $request): JsonResponse
    {
        $reports = BugReport::where('user_id', $request->user()->id)
            ->latest()
            ->get();

        return response()->json(['data' => $reports]);
    }

    public function show(Request $request, string $bugReport): JsonResponse
    {
        $report = BugReport::where('user_id', $request->user()->id)
            ->where('id', $bugReport)
            ->first();
        abort_if(! $report, 404, 'Bug report not found.');

        return response()->json(['data' => $report]);
    }
}
