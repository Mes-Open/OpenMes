<?php

/**
 * Records which build of OpenMES this is (#248): the commit the image was built
 * from and when, next to the release version, so two builds that both say
 * "v0.29.3" can be told apart.
 *
 * Run by backend/Dockerfile while the image is built, without Laravel (nothing
 * is booted yet) and without git (the image has none): it reads the commit
 * straight from the build context's .git directory. Without a .git directory —
 * a downloaded archive, a removed checkout — there is no commit and the file
 * says so; the build date is still recorded.
 *
 * Usage: php scripts/write-build-info.php <path to .git> <output file>
 */
if ($argc < 3) {
    fwrite(STDERR, "Usage: php write-build-info.php <git-dir> <output-file>\n");
    exit(1);
}

[, $gitDir, $output] = $argv;

/** The commit HEAD points at: a detached HEAD, a loose ref or a packed one. */
function resolveCommit(string $gitDir): ?string
{
    $head = @file_get_contents($gitDir.'/HEAD');
    if ($head === false) {
        return null;
    }
    $head = trim($head);

    if (! str_starts_with($head, 'ref:')) {
        return isCommit($head) ? $head : null;
    }

    $ref = trim(substr($head, 4));
    if ($ref === '' || str_contains($ref, '..')) {
        return null;
    }

    $loose = @file_get_contents($gitDir.'/'.$ref);
    if ($loose !== false && isCommit(trim($loose))) {
        return trim($loose);
    }

    $packed = @file($gitDir.'/packed-refs', FILE_IGNORE_NEW_LINES) ?: [];
    foreach ($packed as $line) {
        $parts = explode(' ', $line, 2);
        if (count($parts) === 2 && $parts[1] === $ref && isCommit($parts[0])) {
            return $parts[0];
        }
    }

    return null;
}

function isCommit(string $value): bool
{
    return (bool) preg_match('/^[0-9a-f]{40}$/', $value);
}

/** The release version from config/version.php, read without booting Laravel. */
function releaseVersion(): ?string
{
    if (! function_exists('env')) {
        function env(string $key, mixed $default = null): mixed
        {
            return $default;
        }
    }

    try {
        $config = require __DIR__.'/../config/version.php';

        return is_array($config) && is_string($config['current'] ?? null) ? $config['current'] : null;
    } catch (Throwable) {
        return null;
    }
}

$info = [
    'version' => releaseVersion(),
    'commit' => resolveCommit(rtrim($gitDir, '/')),
    'built_at' => gmdate('Y-m-d\TH:i:s\Z'),
];

if (file_put_contents($output, json_encode($info, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n") === false) {
    fwrite(STDERR, "Could not write {$output}\n");
    exit(1);
}

echo 'Build info: '.json_encode($info, JSON_UNESCAPED_SLASHES)."\n";
