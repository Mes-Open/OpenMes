<?php

namespace App\Support;

/**
 * Which build of OpenMES is running (#248): the commit and the build date that
 * scripts/write-build-info.php recorded when the Docker image was built.
 *
 * Both are optional. A build without a .git directory has no commit and a
 * non-Docker install has no file at all; the UI then shows the version alone.
 * After an in-app update the running code is no longer what the image was
 * built from, so the updater removes the file (forget()) once the update has
 * succeeded. The file also names the version it was written for, and one left
 * from another version is ignored.
 */
final class BuildInfo
{
    public const FILE = 'build-info.json';

    /**
     * @return array{commit: ?string, built_at: ?string}
     */
    public static function get(): array
    {
        return once(function () {
            $none = ['commit' => null, 'built_at' => null];

            $path = self::path();
            if (! is_file($path)) {
                return $none;
            }

            $info = json_decode((string) @file_get_contents($path), true);
            if (! is_array($info) || ($info['version'] ?? null) !== config('version.current')) {
                return $none;
            }

            $commit = $info['commit'] ?? null;
            $builtAt = $info['built_at'] ?? null;

            return [
                'commit' => is_string($commit) && preg_match('/^[0-9a-f]{40}$/', $commit) ? $commit : null,
                'built_at' => is_string($builtAt) && strtotime($builtAt) !== false ? $builtAt : null,
            ];
        });
    }

    /**
     * Drop the record of the image's build: the code running now came from an
     * in-app update, not from that build. Read from the disk on every request,
     * so long-running (Octane) workers stop showing it at once.
     */
    public static function forget(): void
    {
        $path = self::path();
        if (is_file($path)) {
            @unlink($path);
        }
    }

    private static function path(): string
    {
        $path = config('version.build_info_path');

        return is_string($path) && $path !== '' ? $path : base_path(self::FILE);
    }
}
