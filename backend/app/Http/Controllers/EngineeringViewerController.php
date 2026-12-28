<?php

namespace App\Http\Controllers;

use App\Enums\EngineeringPackageType;
use App\Models\EngineeringDocument;
use App\Services\Engineering\EngineeringViewerUrl;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;

/**
 * Serves the files of an extracted interactive-HTML package (#179) as ACTIVE
 * content, isolated from the app.
 *
 * Authorisation is a short-lived capability in the URL path (see
 * EngineeringViewerUrl), tied to the document and its file checksum, not a session: the route runs without session or
 * cookie middleware, so the app's auth cookie is never handed to the package.
 *
 * Isolation does not depend on what the package's own JavaScript does. The
 * package is the author's viewer, so its scripts, inline or not, are trusted
 * to render; what keeps them harmless is:
 *
 *  - `sandbox allow-scripts` without `allow-same-origin`, in the CSP itself, so
 *    the document always runs at an opaque origin, even when a leaked URL is
 *    opened as a top-level page. It cannot read the app's cookies or storage,
 *    touch the parent page, navigate the top window, open popups or submit forms.
 *  - every fetch source in the CSP pinned to this one package's URL prefix. The
 *    package can load its own files and nothing else: not `/api`, not another
 *    engineering document, not an external host.
 *  - `frame-ancestors` pinned to the origin that served it, which is the OpenMES
 *    page that asked for the URL, so no other site can embed it.
 */
class EngineeringViewerController extends Controller
{
    /** Content types the viewer will label; anything else is served as octet-stream + nosniff. */
    private const TYPES = [
        'html' => 'text/html', 'htm' => 'text/html',
        'js' => 'text/javascript', 'mjs' => 'text/javascript',
        'css' => 'text/css', 'json' => 'application/json', 'map' => 'application/json',
        'wasm' => 'application/wasm', 'xml' => 'application/xml', 'txt' => 'text/plain',
        'svg' => 'image/svg+xml', 'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg',
        'gif' => 'image/gif', 'webp' => 'image/webp', 'ico' => 'image/x-icon', 'bmp' => 'image/bmp',
        'woff' => 'font/woff', 'woff2' => 'font/woff2', 'ttf' => 'font/ttf', 'otf' => 'font/otf',
        'glb' => 'model/gltf-binary', 'gltf' => 'model/gltf+json',
    ];

    public function __construct(private EngineeringViewerUrl $urls) {}

    public function serve(int $document, string $token, string $path): Response
    {
        // The token is checked before the document is looked up, and every
        // failure answers the same 403, so the route does not reveal which
        // document ids exist.
        abort_unless($this->urls->isWellFormed($token), 403);
        $engineeringDocument = EngineeringDocument::find($document);
        abort_unless($engineeringDocument && $this->urls->isValid($engineeringDocument, $token), 403);
        abort_unless($engineeringDocument->package_type === EngineeringPackageType::InteractiveHtml, 404);

        $clean = $this->safePath($path);

        $disk = Storage::disk(config('engineering.disk', 'local'));
        $full = "engineering/interactive/{$engineeringDocument->id}/{$clean}";
        abort_unless($disk->exists($full), 404);

        $ext = strtolower(pathinfo($clean, PATHINFO_EXTENSION));
        $contentType = self::TYPES[$ext] ?? 'application/octet-stream';

        $prefix = $this->urls->prefix($engineeringDocument->id, $token);
        $csp = str_replace('{package}', $prefix, config('engineering.viewer_csp'))
            .'; frame-ancestors '.request()->getSchemeAndHttpHost();

        return response($disk->get($full), 200, [
            'Content-Type' => $contentType,
            'Content-Security-Policy' => $csp,
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'no-referrer',
            'Cache-Control' => 'private, max-age=60',
            // The sandboxed package runs at an opaque origin ("null"), so every
            // file it fetches (model data, ES modules, fonts) is a cross-origin
            // request and needs CORS. No credentials are ever involved: the route
            // reads no cookies and the capability is in the URL.
            'Access-Control-Allow-Origin' => '*',
            'Cross-Origin-Resource-Policy' => 'cross-origin',
        ]);
    }

    /**
     * Reject absolute paths, NUL bytes and any `..` segment, so a request can
     * never leave the document's own extraction directory.
     */
    private function safePath(string $path): string
    {
        $clean = str_replace('\\', '/', $path);
        abort_if(
            $clean === '' || str_starts_with($clean, '/') || str_contains($clean, "\0"),
            404,
        );

        abort_if(in_array('..', explode('/', $clean), true), 404);

        return $clean;
    }
}
