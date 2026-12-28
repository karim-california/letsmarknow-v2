<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\SelfUpdateService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use ZipArchive;

/**
 * Protected self-update endpoints for cPanel deployment.
 *
 * GET  /api/v1/system/self-update  Verify deploy token, inspect version
 * POST /api/v1/system/self-update  Upload flat deploy zip, extract in place
 *
 * Matches the wp-exam auto-deploy contract. First upload is manual;
 * after that auto-deploy.ps1/.sh posts here with the deploy token.
 */
class SelfUpdateController extends Controller
{
    public function __construct(private readonly SelfUpdateService $service) {}

    public function status(Request $request): JsonResponse
    {
        if (! $this->service->isAuthorized($request)) {
            return $this->unauthorized();
        }

        return response()->json([
            'status' => 'success',
            'is_success' => true,
            'is_zip_supported' => class_exists(ZipArchive::class),
            'version' => $this->service->readVersionInfo(),
        ]);
    }

    public function update(Request $request): JsonResponse
    {
        if (! $this->service->isAuthorized($request)) {
            return $this->unauthorized();
        }

        $file = $request->file('package') ?? $request->file('file');

        if ($file === null || ! $file->isValid()) {
            return response()->json([
                'status' => 'error',
                'is_success' => false,
                'message' => 'No valid deployment zip uploaded (expected multipart field "package" or "file").',
            ], 422);
        }

        $size = (int) $file->getSize();
        $max = $this->service->maxZipBytes();

        if ($size <= 0 || $size > $max) {
            return response()->json([
                'status' => 'error',
                'is_success' => false,
                'message' => 'Deployment zip size is invalid or exceeds '.round($max / 1024 / 1024).' MB limit.',
            ], 422);
        }

        $result = $this->service->applyZip($file->getRealPath());

        return response()->json($result, $result['is_success'] ? 200 : 422);
    }

    private function unauthorized(): JsonResponse
    {
        return response()->json([
            'status' => 'unauthorized',
            'is_success' => false,
            'message' => 'Unauthorized: valid deploy token required.',
        ], 401);
    }
}
