<?php

declare(strict_types=1);

/*
 * Maintained PHP syntax-lint command for maatify/php-eligibility.
 *
 * Usage:
 *   php tools/php-lint.php [--list-files] [<path> ...]
 *
 * With no arguments, lints every package-owned PHP path (src, tests, examples,
 * consumer-harness, this tools root, and the PHP-CS-Fixer configuration).
 * Directory scans skip vendor/ and version-control internals at any depth.
 * --list-files prints the discovered files instead of checking their syntax.
 */

use function Maatify\Eligibility\Tools\packagePhpSourceFiles;
use function Maatify\Eligibility\Tools\packagePhpSourceRoots;

require_once __DIR__ . '/php-source-directories.php';

$roots = array_slice($argv ?? [], 1);
$listFiles = ($roots[0] ?? null) === '--list-files';
if ($listFiles) {
    array_shift($roots);
}

try {
    $files = packagePhpSourceFiles($roots === [] ? packagePhpSourceRoots(dirname(__DIR__)) : $roots);
} catch (InvalidArgumentException $exception) {
    fwrite(STDERR, $exception->getMessage() . PHP_EOL);
    exit(1);
}
if ($files === []) {
    fwrite(STDERR, "error: no PHP files found to lint.\n");
    exit(1);
}

$failures = [];
foreach ($files as $file) {
    if ($listFiles) {
        echo $file->getPathname(), PHP_EOL;
        continue;
    }

    $output = [];
    $exitCode = 0;
    exec(sprintf(
        '%s -l %s 2>&1',
        escapeshellarg(PHP_BINARY),
        escapeshellarg($file->getPathname()),
    ), $output, $exitCode);

    if ($exitCode !== 0) {
        $failures[] = $file->getPathname() . PHP_EOL . implode(PHP_EOL, $output);
        continue;
    }

    // PHP 8.4 rejects pipes in the native lint. Keep that source boundary
    // for developers running the same check with PHP 8.5.
    $source = file_get_contents($file->getPathname());
    if ($source === false) {
        $failures[] = $file->getPathname() . ': could not read the PHP source.';
        continue;
    }

    foreach (token_get_all($source) as $token) {
        if (is_array($token) && token_name($token[0]) === 'T_PIPE') {
            $failures[] = sprintf('%s:%d: pipe operators require PHP 8.5. Eligibility source must parse on PHP 8.4.', $file->getPathname(), $token[2]);
            break;
        }
    }
}

if ($listFiles) {
    exit(0);
}

if ($failures !== []) {
    fwrite(STDERR, implode(PHP_EOL, $failures) . PHP_EOL);
    fwrite(STDERR, sprintf("PHP syntax lint failed for %d file(s).\n", count($failures)));
    exit(1);
}

printf("PHP syntax lint passed: %d file(s) checked.\n", count($files));
