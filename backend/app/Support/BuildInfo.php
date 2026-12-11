<?php

namespace App\Support;

/**
 * Which build of OpenMES is running (#248): the commit and the build date that
 * scripts/write-build-info.php recorded when the Docker image was built.
 *
 * Both are optional. A build without a .git directory has no commit and a
 * non-Docker install has no file at all; the UI then shows the version alone.
 * The file names the version it was written for: after an in-app update the
 * code is newer than the image, so a file left from the old version describes
 * a build that is no longer running and is ignored.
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

            $path = config('version.build_info_path') ?? base_path(self::FILE);
            if (! is_string($path) || ! is_file($path)) {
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
}
