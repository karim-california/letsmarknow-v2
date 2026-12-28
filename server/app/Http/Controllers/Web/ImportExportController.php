<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Api\Concerns\ScopesToOrganization;
use App\Http\Controllers\Controller;
use App\Models\Space;
use App\Services\ImportExportService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use InvalidArgumentException;

class ImportExportController extends Controller
{
    use ScopesToOrganization;

    public function __construct(private ImportExportService $service) {}

    public function index(Request $request)
    {
        $org = $this->activeOrganization($request);

        return Inertia::render('ImportExport', [
            'organization' => ['id' => $org->id, 'name' => $org->name],
            'spaces' => Space::where('organization_id', $org->id)
                ->orderBy('position')->get(['id', 'name']),
            // Set by preview()/commit() redirects; null on a fresh visit.
            'preview' => $request->session()->get('import_preview'),
            'result' => $request->session()->get('import_result'),
        ]);
    }

    /**
     * Parse the upload and stash its content in the session so commit() does
     * not need a re-upload. Creates nothing in the database.
     */
    public function preview(Request $request): RedirectResponse
    {
        $this->activeOrganization($request);
        $request->validate([
            'file' => ['required', 'file', 'max:5120'],
            'format' => ['nullable', 'string', Rule::in(ImportExportService::IMPORT_FORMATS)],
        ]);

        $file = $request->file('file');
        $content = file_get_contents($file->getRealPath());
        if ($content === false) {
            return back()->withErrors(['file' => 'The uploaded file could not be read.']);
        }

        try {
            $normalized = $this->service->parse($content, $request->input('format'), $file->getClientOriginalName());
        } catch (InvalidArgumentException $e) {
            return back()->withErrors(['file' => $e->getMessage()]);
        }

        $request->session()->put('import_content', $content);
        $request->session()->put('import_format', $normalized['format']);
        $request->session()->forget('import_result');
        $request->session()->put('import_preview', array_merge(
            $this->service->summarize($normalized),
            ['filename' => $file->getClientOriginalName()],
        ));

        return redirect('/import-export')
            ->with('success', "Preview ready: {$normalized['counts']['items']} item(s) found. Nothing has been imported yet.");
    }

    /** Commit the previewed upload (session), or a fresh file if one is attached. */
    public function commit(Request $request): RedirectResponse
    {
        $org = $this->activeOrganization($request);
        $validated = $request->validate([
            'file' => ['nullable', 'file', 'max:5120'],
            'format' => ['nullable', 'string', Rule::in(ImportExportService::IMPORT_FORMATS)],
            'space_id' => ['nullable', 'uuid'],
            'dedupe' => ['nullable', 'boolean'],
        ]);

        if ($request->hasFile('file')) {
            $file = $request->file('file');
            $content = file_get_contents($file->getRealPath());
            $format = $validated['format'] ?? null;
            $filename = $file->getClientOriginalName();
            if ($content === false) {
                return back()->withErrors(['file' => 'The uploaded file could not be read.']);
            }
        } else {
            $content = $request->session()->get('import_content');
            $format = $request->session()->get('import_format');
            $filename = null;
            if (! is_string($content) || $content === '') {
                return back()->withErrors(['file' => 'Upload a file and preview it before importing.']);
            }
        }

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
            return back()->withErrors(['file' => $e->getMessage()]);
        }

        $request->session()->forget(['import_content', 'import_format', 'import_preview']);
        $request->session()->put('import_result', $result);

        $created = $result['created'];
        $skipped = $result['skipped']['items'];
        return redirect('/import-export')->with('success',
            "Imported {$created['items']} item(s) into \"{$result['space_name']}\" "
            ."({$created['collections']} new collection(s), {$created['groups']} new group(s), {$skipped} duplicate(s) skipped).");
    }

    public function download(Request $request): Response|RedirectResponse
    {
        $org = $this->activeOrganization($request);
        $request->validate([
            'format' => ['nullable', 'string', Rule::in(ImportExportService::EXPORT_FORMATS)],
        ]);

        try {
            $rendered = $this->service->renderExport($org, (string) $request->input('format', 'json'));
        } catch (InvalidArgumentException $e) {
            return back()->withErrors(['format' => $e->getMessage()]);
        }

        return response($rendered['content'], 200, [
            'Content-Type' => $rendered['content_type'],
            'Content-Disposition' => 'attachment; filename="'.$rendered['filename'].'"',
        ]);
    }
}
