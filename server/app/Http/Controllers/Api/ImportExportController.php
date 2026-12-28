<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\ScopesToOrganization;
use App\Http\Controllers\Controller;
use App\Services\ImportExportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

class ImportExportController extends Controller
{
    use ScopesToOrganization;

    public function __construct(private ImportExportService $service) {}

    /** Parse only; creates nothing. Multipart file upload or JSON {format, content}. */
    public function preview(Request $request): JsonResponse
    {
        $this->activeOrganization($request); // membership check; preview is still org-scoped auth
        [$content, $format, $filename] = $this->extractImportInput($request);

        try {
            $normalized = $this->service->parse($content, $format, $filename);
        } catch (InvalidArgumentException $e) {
            return $this->unprocessable($e);
        }

        return response()->json(['data' => $this->service->summarize($normalized)]);
    }

    /** Parse + create into space_id, or a new "Imported" space. Dedupe by URL within the org. */
    public function commit(Request $request): JsonResponse
    {
        $org = $this->activeOrganization($request);
        $validated = $request->validate([
            'space_id' => ['nullable', 'uuid'],
            'dedupe' => ['nullable', 'boolean'],
        ]);
        [$content, $format, $filename] = $this->extractImportInput($request);

        try {
            $normalized = $this->service->parse($content, $format, $filename);
            $result = $this->service->import(
                $org,
                $request->user(),
                $normalized,
                $validated['space_id'] ?? null,
                $validated['dedupe'] ?? true,
            );
        } catch (InvalidArgumentException $e) {
            return $this->unprocessable($e);
        }

        return response()->json(['data' => array_merge(
            ['format' => $normalized['format']],
            $result,
        )]);
    }

    /** File download (no envelope), org-scoped. GET ?format= or POST {format}. */
    public function export(Request $request): Response|JsonResponse
    {
        $org = $this->activeOrganization($request);
        $request->validate([
            'format' => ['nullable', 'string', Rule::in(ImportExportService::EXPORT_FORMATS)],
        ]);

        try {
            $rendered = $this->service->renderExport($org, (string) $request->input('format', 'json'));
        } catch (InvalidArgumentException $e) {
            return $this->unprocessable($e);
        }

        return response($rendered['content'], 200, [
            'Content-Type' => $rendered['content_type'],
            'Content-Disposition' => 'attachment; filename="'.$rendered['filename'].'"',
        ]);
    }

    /**
     * @return array{0:string,1:?string,2:?string} [content, format, filename]
     */
    private function extractImportInput(Request $request): array
    {
        $request->validate([
            'file' => ['nullable', 'file', 'max:10240'],
            'format' => ['nullable', 'string', Rule::in(ImportExportService::IMPORT_FORMATS)],
            'content' => ['nullable'],
        ]);

        if ($request->hasFile('file')) {
            $file = $request->file('file');
            $content = file_get_contents($file->getRealPath());
            abort_if($content === false, 422, 'The uploaded file could not be read.');
            return [$content, $request->input('format'), $file->getClientOriginalName()];
        }

        $content = $request->input('content');
        if (is_array($content)) {
            $content = json_encode($content);
        }
        abort_if(! is_string($content) || trim($content) === '', 422,
            'Provide an uploaded file or a non-empty content string.');

        return [$content, $request->input('format'), null];
    }

    private function unprocessable(InvalidArgumentException $e): JsonResponse
    {
        return response()->json([
            'message' => $e->getMessage(),
            'errors' => ['content' => [$e->getMessage()]],
        ], 422);
    }
}
