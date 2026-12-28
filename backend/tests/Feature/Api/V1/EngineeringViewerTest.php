<?php

namespace Tests\Feature\Api\V1;

use App\Models\EngineeringDocument;
use App\Models\Material;
use App\Models\User;
use App\Services\Engineering\EngineeringViewerUrl;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;
use ZipArchive;

/**
 * #179 Phase 3 — interactive-HTML packages are validated + extracted on upload,
 * and served only through a short-lived signed URL behind a strict CSP.
 */
class EngineeringViewerTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Material $material;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\RolesAndPermissionsSeeder::class);
        Storage::fake('local');

        $this->admin = User::factory()->create();
        $this->admin->assignRole('Admin');
        $this->material = Material::factory()->create();
    }

    private function zip(array $entries): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'engzip').'.zip';
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        foreach ($entries as $name => $content) {
            $zip->addFromString($name, $content);
        }
        $zip->close();

        return new UploadedFile($path, 'ASSEMBLY-1000-B-viewer.zip', 'application/zip', null, true);
    }

    private function upload(UploadedFile $file, array $extra = []): int
    {
        return $this->actingAs($this->admin)
            ->postJson('/api/v1/engineering-documents', array_merge([
                'file' => $file,
                'entity_type' => 'material',
                'entity_id' => $this->material->id,
                'revision' => 'B',
                'entry_point' => 'index.html',
            ], $extra))
            ->assertCreated()
            ->json('data.id');
    }

    public function test_valid_package_is_extracted_with_entry_point(): void
    {
        $id = $this->upload($this->zip([
            'index.html' => '<html><body>viewer</body></html>',
            'viewer.js' => 'console.log(1)',
            'assets/style.css' => 'body{}',
        ]));

        $doc = EngineeringDocument::find($id);
        $this->assertSame('interactive_html', $doc->package_type->value);
        $this->assertSame('index.html', $doc->entry_point);
        $this->assertGreaterThan(0, $doc->extracted_size);
        Storage::disk('local')->assertExists("engineering/interactive/{$doc->id}/index.html");
        Storage::disk('local')->assertExists("engineering/interactive/{$doc->id}/assets/style.css");
    }

    public function test_single_html_package_is_extracted_and_viewable(): void
    {
        $id = $this->actingAs($this->admin)
            ->postJson('/api/v1/engineering-documents', [
                'file' => UploadedFile::fake()->createWithContent('viewer.html', '<html><body>SINGLE FILE VIEW</body></html>'),
                'entity_type' => 'material', 'entity_id' => $this->material->id, 'revision' => 'H',
            ])->assertCreated()->json('data.id');

        $doc = EngineeringDocument::find($id);
        $this->assertSame('index.html', $doc->entry_point);

        $url = $this->actingAs($this->admin)
            ->getJson("/api/v1/engineering-documents/{$id}/viewer-url")->assertOk()->json('data.url');

        $this->get($url)->assertOk()->assertSee('SINGLE FILE VIEW', false);
    }

    public function test_zip_slip_is_rejected(): void
    {
        $this->actingAs($this->admin)
            ->postJson('/api/v1/engineering-documents', [
                'file' => $this->zip(['index.html' => 'ok', '../escape.html' => 'evil']),
                'entity_type' => 'material', 'entity_id' => $this->material->id, 'revision' => 'B',
            ])
            ->assertStatus(422);

        $this->assertDatabaseCount('engineering_documents', 0);
    }

    public function test_oversized_extracted_entry_is_rejected(): void
    {
        // The per-file extraction cap is enforced on the REAL streamed bytes, so an
        // entry exceeding it is aborted (a zip-bomb can't inflate into memory).
        config(['engineering.max_extracted_file_bytes' => 16]);

        $this->actingAs($this->admin)
            ->postJson('/api/v1/engineering-documents', [
                'file' => $this->zip(['index.html' => str_repeat('A', 64)]),
                'entity_type' => 'material', 'entity_id' => $this->material->id, 'revision' => 'B',
            ])
            ->assertStatus(422);

        // The rejected upload leaves nothing behind.
        $this->assertDatabaseCount('engineering_documents', 0);
    }

    public function test_disallowed_inner_type_is_rejected(): void
    {
        $this->actingAs($this->admin)
            ->postJson('/api/v1/engineering-documents', [
                'file' => $this->zip(['index.html' => 'ok', 'shell.php' => '<?php system($_GET[0]);']),
                'entity_type' => 'material', 'entity_id' => $this->material->id, 'revision' => 'B',
            ])
            ->assertStatus(422);
    }

    public function test_viewer_url_is_issued_and_serves_the_package_with_csp(): void
    {
        $id = $this->upload($this->zip(['index.html' => '<html>MODEL</html>']));

        $url = $this->actingAs($this->admin)
            ->getJson("/api/v1/engineering-documents/{$id}/viewer-url")
            ->assertOk()
            ->json('data.url');

        // The capability URL serves the entry point (no auth session needed).
        $res = $this->get($url)
            ->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff');

        $csp = $res->headers->get('Content-Security-Policy');
        $this->assertStringContainsString("default-src 'none'", $csp);
        // The CSP sandbox forces an opaque origin even on a top-level (non-iframe)
        // load, without allow-same-origin — so a leaked signed URL can't be turned
        // into a same-origin, cookie-credentialed page.
        $this->assertStringContainsString('sandbox allow-scripts', $csp);
        $this->assertStringNotContainsString('allow-same-origin', $csp);
        $this->assertStringContainsString('MODEL', $res->getContent());
    }

    /** Prefix (".../engineering/viewer/{id}/{token}/") of the URL the API issues. */
    private function viewerPrefix(int $id): string
    {
        $url = $this->actingAs($this->admin)
            ->getJson("/api/v1/engineering-documents/{$id}/viewer-url")->assertOk()->json('data.url');

        return substr($url, 0, strrpos($url, '/') + 1);
    }

    public function test_relative_assets_load_from_the_same_prefix_without_rewriting(): void
    {
        // A viewer pulls its model through fetch(), imports modules and loads
        // fonts from CSS. Those relative URLs keep the page's directory, so they
        // must work with nothing rewritten in the HTML.
        $html = '<html><head><link rel="stylesheet" href="assets/app.css"></head>'
            .'<body><script src="viewer.js"></script></body></html>';
        $id = $this->upload($this->zip([
            'index.html' => $html,
            'viewer.js' => 'fetch("model/assembly.json")',
            'assets/app.css' => 'body{color:red}',
            'model/assembly.json' => '{"name":"ASSEMBLY-1000"}',
        ]));
        $prefix = $this->viewerPrefix($id);

        $this->assertSame($html, $this->get($prefix.'index.html')->assertOk()->getContent());

        $js = $this->get($prefix.'viewer.js')->assertOk();
        $this->assertStringStartsWith('text/javascript', $js->headers->get('Content-Type'));

        $css = $this->get($prefix.'assets/app.css')->assertOk();
        $this->assertStringStartsWith('text/css', $css->headers->get('Content-Type'));

        // The sandboxed package runs at an opaque origin, so its own fetches are
        // cross-origin and need CORS, without credentials.
        $model = $this->get($prefix.'model/assembly.json')->assertOk()
            ->assertHeader('Access-Control-Allow-Origin', '*')
            ->assertSee('ASSEMBLY-1000', false);
        $this->assertNull($model->headers->get('Access-Control-Allow-Credentials'));
    }

    public function test_csp_scopes_every_source_to_the_package_and_allows_inline_viewers(): void
    {
        $id = $this->upload($this->zip(['index.html' => '<script>render()</script>']));
        $prefix = $this->viewerPrefix($id);

        $csp = $this->get($prefix.'index.html')->assertOk()->headers->get('Content-Security-Policy');
        $directives = collect(explode(';', $csp))
            ->map(fn ($d) => trim($d))->filter()
            ->mapWithKeys(fn ($d) => [strtok($d, ' ') => $d]);

        // Single-file CAD exports carry their viewer inline, WebGL viewers compile
        // WebAssembly at runtime.
        $this->assertStringContainsString("'unsafe-inline'", $directives['script-src']);
        $this->assertStringContainsString("'wasm-unsafe-eval'", $directives['script-src']);

        // Every fetch directive names this package's prefix and no broader source:
        // not the bare app origin, not 'self', not a wildcard.
        $origin = rtrim(url('/'), '/');
        foreach (['script-src', 'style-src', 'img-src', 'font-src', 'connect-src', 'worker-src', 'media-src'] as $name) {
            $sources = array_slice(explode(' ', $directives[$name]), 1);
            $this->assertContains($prefix, $sources, $name);
            $this->assertNotContains($origin, $sources, $name);
            $this->assertNotContains($origin.'/', $sources, $name);
            $this->assertNotContains("'self'", $sources, $name);
            $this->assertNotContains('*', $sources, $name);
            foreach ($sources as $source) {
                $this->assertFalse(
                    str_starts_with($source, 'http') && $source !== $prefix,
                    "{$name} allows {$source}",
                );
            }
        }

        $this->assertSame("default-src 'none'", $directives['default-src']);
        $this->assertSame("frame-src 'none'", $directives['frame-src']);
        $this->assertSame("form-action 'none'", $directives['form-action']);
        $this->assertSame('frame-ancestors '.$origin, $directives['frame-ancestors']);
        $this->assertSame('sandbox allow-scripts', $directives['sandbox']);
    }

    public function test_viewer_requires_a_valid_token(): void
    {
        $doc = EngineeringDocument::factory()->create([
            'entity_type' => 'material', 'entity_id' => $this->material->id,
            'package_type' => 'interactive_html', 'entry_point' => 'index.html',
        ]);
        $other = EngineeringDocument::factory()->create([
            'entity_type' => 'material', 'entity_id' => $this->material->id,
            'package_type' => 'interactive_html', 'entry_point' => 'index.html',
        ]);
        $urls = app(EngineeringViewerUrl::class);
        $valid = $urls->make($doc);
        $token = explode('/', $valid)[6];
        [$expires, $mac] = explode('.', $token);

        // No token at all, or the old query-string signature: no route matches.
        $this->get("/engineering/viewer/{$doc->id}/index.html")->assertNotFound();

        // Tampered MAC, or an expiry pushed forward without re-signing.
        $this->get("/engineering/viewer/{$doc->id}/{$expires}.".str_repeat('0', 64).'/index.html')->assertForbidden();
        $this->get("/engineering/viewer/{$doc->id}/".($expires + 3600).".{$mac}/index.html")->assertForbidden();

        // A token for one document does not open another.
        $this->get("/engineering/viewer/{$other->id}/{$token}/index.html")->assertForbidden();

        // A document id that does not exist answers like a bad token.
        $this->get('/engineering/viewer/999999/'.$token.'/index.html')->assertForbidden();

        // Replacing the document's file invalidates links issued for the old one.
        $doc->forceFill(['checksum' => hash('sha256', 'replaced')])->save();
        $this->get($valid)->assertForbidden();
        $valid = $urls->make($doc->fresh());
        $this->get($valid)->assertNotFound(); // token accepted; the factory row has no extracted files

        // An expired token is refused.
        $this->travel((int) config('engineering.viewer_url_ttl') + 1)->seconds();
        $this->get($valid)->assertForbidden();
    }

    public function test_non_interactive_document_has_no_viewer(): void
    {
        $doc = EngineeringDocument::factory()->create([
            'entity_type' => 'material', 'entity_id' => $this->material->id,
        ]); // neutral_cad by default

        $this->actingAs($this->admin)
            ->getJson("/api/v1/engineering-documents/{$doc->id}/viewer-url")
            ->assertStatus(422);
    }

    public function test_viewer_blocks_path_traversal(): void
    {
        $id = $this->upload($this->zip(['index.html' => 'ok']));
        $doc = EngineeringDocument::find($id);

        // A valid token pointing at a traversal path must 404, not escape the dir.
        $this->get(app(EngineeringViewerUrl::class)->make($doc, '../../../.env'))->assertNotFound();
        $this->get(app(EngineeringViewerUrl::class)->make($doc, 'a/../../../../.env'))->assertNotFound();
    }
}
