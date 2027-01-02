<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Windows and macOS file systems ignore letter case. Two paths that differ only
 * in case (ProductionFlow.jsx next to productionFlow.js) check out as one file
 * there, and an import resolves to whichever the system picks, so the desktop
 * build on those platforms fails while Linux CI stays green. Imports leave out
 * the extension, so script files are compared without it: ProductionFlow.jsx
 * and productionFlow.js both answer to './ProductionFlow'.
 */
class NoCaseCollidingPathsTest extends TestCase
{
    private const DIRECTORIES = ['app', 'bootstrap', 'config', 'database', 'lang', 'resources', 'routes', 'tests'];

    public function test_no_two_source_paths_differ_only_in_letter_case(): void
    {
        $root = dirname(__DIR__, 2);
        $seen = [];
        $collisions = [];

        foreach (self::DIRECTORIES as $directory) {
            $path = $root.DIRECTORY_SEPARATOR.$directory;
            if (! is_dir($path)) {
                continue;
            }

            $files = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($path, RecursiveDirectoryIterator::SKIP_DOTS),
                RecursiveIteratorIterator::LEAVES_ONLY,
            );

            foreach ($files as $file) {
                $relative = substr($file->getPathname(), strlen($root) + 1);
                if (str_starts_with($relative, 'bootstrap'.DIRECTORY_SEPARATOR.'cache')) {
                    continue;
                }

                $name = preg_replace('/\.(jsx?|tsx?|mjs)$/', '', $relative);
                $key = mb_strtolower($name);
                if (isset($seen[$key]) && $seen[$key][0] !== $name) {
                    $collisions[] = $seen[$key][1].' <-> '.$relative;
                }
                $seen[$key] ??= [$name, $relative];
            }
        }

        $this->assertSame([], $collisions, 'Paths that differ only in letter case break checkouts and builds on Windows and macOS.');
    }
}
