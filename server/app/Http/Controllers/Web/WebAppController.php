<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use Illuminate\Http\Response;

/**
 * Serves the old web UI SPA (src/web, built into public/webapp/ at deploy
 * time with vite base /webapp/) for every /web and /web/* GET request.
 * The SPA talks to the same-origin /api/v1; Laravel only hands it the
 * built index.html (static assets under /webapp/ are served as files).
 */
class WebAppController extends Controller
{
    public function __invoke(): Response
    {
        $indexPath = $this->indexPath();

        if (! is_file($indexPath)) {
            return response(
                "LetsMarkNow web UI is not built. Run the deploy build to generate public/webapp/index.html.\n",
                503,
            )->header('Content-Type', 'text/plain; charset=UTF-8');
        }

        $html = (string) file_get_contents($indexPath);

        if (config('demo.enabled')) {
            $html = $this->injectDemoLogin($html);
        }

        return response($html, 200)
            ->header('Content-Type', 'text/html; charset=UTF-8')
            // index.html references hashed assets; never serve a stale copy.
            ->header('Cache-Control', 'no-cache, must-revalidate');
    }

    private function indexPath(): string
    {
        $configured = (string) config('webapp.index_path', 'webapp/index.html');

        // Absolute paths (tests point this at a temp fixture) are used
        // as-is; relative paths resolve under public/.
        if (str_starts_with($configured, '/') || preg_match('/^[A-Za-z]:[\\\\\/]/', $configured) === 1) {
            return $configured;
        }

        return public_path($configured);
    }

    /**
     * Prefill the default demo account on the SPA login page while it is
     * enabled (DEMO_USER_ENABLED), mirroring the old Inertia demoLogin
     * prop. Injected before </head> so it is set before the SPA boots.
     */
    private function injectDemoLogin(string $html): string
    {
        // HEX flags keep a credential containing "</script>" or quotes
        // from breaking out of the script block.
        $json = json_encode([
            'email' => (string) config('demo.email'),
            'password' => (string) config('demo.password'),
        ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);

        if ($json === false) {
            return $html;
        }

        $script = '<script>window.__LMN_DEMO__='.$json.';</script>';

        $headClose = stripos($html, '</head>');
        if ($headClose !== false) {
            return substr($html, 0, $headClose).$script.substr($html, $headClose);
        }

        return $script.$html;
    }
}
