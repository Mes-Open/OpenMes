<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Engineering documents (#179)
    |--------------------------------------------------------------------------
    | Limits and allowlists for CAD / engineering-document uploads. The
    | extraction limits and the interactive-HTML viewer land in a later phase;
    | Phase 1 stores every package type as a downloadable blob.
    */

    'disk' => env('ENGINEERING_DISK', 'local'), // private disk (storage/app/private)

    'max_upload_bytes' => (int) env('ENGINEERING_MAX_UPLOAD_BYTES', 100 * 1024 * 1024),      // 100 MB
    'max_extracted_bytes' => (int) env('ENGINEERING_MAX_EXTRACTED_BYTES', 500 * 1024 * 1024), // 500 MB (Phase 3)
    // Per-file cap on a single extracted entry. Enforced while streaming the
    // entry out (never trusting the archive's declared size), so a zip-bomb
    // entry is aborted after this many bytes instead of inflating into memory.
    'max_extracted_file_bytes' => (int) env('ENGINEERING_MAX_EXTRACTED_FILE_BYTES', 64 * 1024 * 1024), // 64 MB
    'max_files' => (int) env('ENGINEERING_MAX_FILES', 2000),                                  // (Phase 3)

    /*
     | Extension allowlist -> package type. The upload is rejected unless its
     | extension is listed here. Keys are lower-case, no dot.
     */
    'extensions' => [
        'step' => 'neutral_cad',
        'stp' => 'neutral_cad',
        'iges' => 'neutral_cad',
        'igs' => 'neutral_cad',
        'eprt' => 'edrawings_native',
        'easm' => 'edrawings_native',
        'edrw' => 'edrawings_native',
        'pdf' => 'pdf',
        'jpg' => 'image',
        'jpeg' => 'image',
        'png' => 'image',
        'gif' => 'image',
        'webp' => 'image',
        'zip' => 'interactive_html',
        'html' => 'interactive_html',
    ],

    /*
     | Interactive-HTML viewer (Phase 3). A zip package is validated (zip-slip,
     | counts, size, inner-extension allowlist) and extracted to an isolated
     | per-document directory, then served through a signed, CSP-locked route.
     */
    'inner_extensions' => [
        'html', 'htm', 'js', 'mjs', 'css', 'json', 'map', 'wasm',
        'svg', 'png', 'jpg', 'jpeg', 'gif', 'webp', 'ico', 'bmp',
        'woff', 'woff2', 'ttf', 'otf', 'eot',
        'bin', 'glb', 'gltf', 'obj', 'stl', 'txt', 'xml',
    ],

    // How long one opened viewer keeps working. Viewers load parts of a large
    // assembly on demand, so this covers an operator keeping it open for a step.
    'viewer_url_ttl' => (int) env('ENGINEERING_VIEWER_TTL', 1800),

    /*
     | Content-Security-Policy served with every viewer response. `{package}` is
     | replaced with the absolute URL of this one package's directory (scheme,
     | host and the capability path, ending in a slash), so every fetch source
     | below matches the package's own files and nothing else on the server.
     |
     | `sandbox allow-scripts` without `allow-same-origin` puts the document at an
     | opaque origin, also when a leaked URL is opened outside the iframe. That is
     | the isolation boundary, and the reason the script sources can be generous:
     | CAD exporters write single-file viewers with inline scripts, and WebGL
     | viewers compile shaders and WebAssembly at runtime. Allowing that gives the
     | package nothing it did not already have through its own .js files, because
     | the package author writes those too.
     |
     | `connect-src` is the package prefix only, so viewer code can read its model
     | files but cannot call `/api`, another document or an external host.
     | `frame-ancestors` is appended at request time.
     */
    'viewer_csp' => "sandbox allow-scripts; default-src 'none'; "
        ."script-src {package} 'unsafe-inline' 'unsafe-eval' 'wasm-unsafe-eval' blob: data:; "
        ."style-src {package} 'unsafe-inline' blob: data:; "
        .'img-src {package} data: blob:; '
        .'font-src {package} data: blob:; '
        .'connect-src {package} data: blob:; '
        .'worker-src {package} blob:; '
        .'media-src {package} data: blob:; '
        ."frame-src 'none'; object-src 'none'; base-uri 'none'; form-action 'none'",
];
