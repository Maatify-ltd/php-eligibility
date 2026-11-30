<?php

declare(strict_types=1);

namespace Maatify\Eligibility\Tools;

use FilesystemIterator;
use InvalidArgumentException;
use RecursiveCallbackFilterIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/** @return list<string> Package-owned roots, including the fixer configuration. */
function packagePhpSourceRoots(string $repository): array
{
    return [
        $repository . '/src',
        $repository . '/tests',
        $repository . '/examples',
        $repository . '/tools',
        $repository . '/consumer-harness',
        $repository . '/.php-cs-fixer.dist.php',
    ];
}

/**
 * The common syntax and PER-CS file inventory includes owned hidden PHP and
 * prunes dependencies and version-control internals anywhere below a root.
 *
 * @param list<string> $roots
 * @return list<SplFileInfo>
 *
 * @throws InvalidArgumentException When a root is neither a file nor a directory.
 */
function packagePhpSourceFiles(array $roots): array
{
    $excludedDirectories = ['vendor', '.svn', '_svn', 'CVS', '_darcs', '.arch-params', '.monotone', '.bzr', '.git', '.hg'];
    $sources = [];
    foreach ($roots as $root) {
        $path = realpath($root);
        if ($path === false || (!is_dir($path) && !is_file($path))) {
            throw new InvalidArgumentException(sprintf('PHP source path is not a file or directory: %s', $root));
        }

        if (is_file($path)) {
            $file = new SplFileInfo($path);
            if ($file->getExtension() === 'php') {
                $sources[] = $file;
            }

            continue;
        }

        $owned = new RecursiveCallbackFilterIterator(
            new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
            static fn(SplFileInfo $entry): bool => $entry->isDir()
                ? !in_array($entry->getFilename(), $excludedDirectories, true)
                : $entry->isFile() && $entry->getExtension() === 'php',
        );
        foreach (new RecursiveIteratorIterator($owned) as $file) {
            if ($file instanceof SplFileInfo) {
                $sources[] = $file;
            }
        }
    }

    return $sources;
}
