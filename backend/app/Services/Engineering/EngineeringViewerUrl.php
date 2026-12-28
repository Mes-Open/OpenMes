<?php

namespace App\Services\Engineering;

use App\Models\EngineeringDocument;
use Illuminate\Encryption\MissingAppKeyException;

/**
 * Short-lived capability URLs for an interactive-HTML engineering package.
 *
 * The capability lives in a PATH segment, not in the query string:
 *
 *     /engineering/viewer/{document}/{expires}.{mac}/{path}
 *
 * A real viewer package loads most of its files itself: the model data through
 * `fetch()`, scripts through module imports, fonts and images through CSS
 * `url()`. Every one of those is a relative URL, and a relative URL keeps the
 * directory of the page that made the request but drops its query string. With
 * the token in the path, each such request stays inside the same authorised
 * prefix, so the package works unmodified and nothing has to rewrite its HTML.
 *
 * The prefix is also what the viewer's Content-Security-Policy is pinned to, so
 * the package can reach its own files and nothing else on the server.
 */
class EngineeringViewerUrl
{
    public function make(EngineeringDocument $document, ?string $path = null): string
    {
        $expires = now()->addSeconds($this->ttl())->getTimestamp();

        return $this->prefix($document->id, $this->token($document, $expires))
            .ltrim($path ?? (string) $document->entry_point, '/');
    }

    /**
     * Absolute URL of the directory every file of this package is served under,
     * ending in a slash. Used for the CSP source list.
     */
    public function prefix(int $documentId, string $token): string
    {
        return url("/engineering/viewer/{$documentId}/{$token}").'/';
    }

    /** Cheap shape-and-expiry check, before the document is even looked up. */
    public function isWellFormed(string $token): bool
    {
        return preg_match('/^(\d{1,12})\.[a-f0-9]{64}$/', $token, $m) === 1
            && (int) $m[1] >= now()->getTimestamp();
    }

    public function isValid(EngineeringDocument $document, string $token): bool
    {
        if (! $this->isWellFormed($token)) {
            return false;
        }

        [$expires, $mac] = explode('.', $token);

        return hash_equals($this->mac($document, (int) $expires), $mac);
    }

    private function token(EngineeringDocument $document, int $expires): string
    {
        return $expires.'.'.$this->mac($document, $expires);
    }

    /**
     * The package checksum is part of the message, so a link stops working the
     * moment the document's file is replaced, not only when it expires.
     */
    private function mac(EngineeringDocument $document, int $expires): string
    {
        return hash_hmac(
            'sha256',
            "{$document->id}|{$expires}|{$document->checksum}",
            $this->key(),
        );
    }

    /**
     * A key used for nothing but viewer links, derived from APP_KEY. Without an
     * APP_KEY every link would be forgeable, so refuse to issue or accept any.
     */
    private function key(): string
    {
        $key = (string) config('app.key');
        if (str_starts_with($key, 'base64:')) {
            $key = (string) base64_decode(substr($key, 7), true);
        }

        throw_if($key === '', MissingAppKeyException::class);

        return hash_hkdf('sha256', $key, 32, 'openmes-engineering-viewer');
    }

    private function ttl(): int
    {
        return max((int) config('engineering.viewer_url_ttl', 1800), 60);
    }
}
