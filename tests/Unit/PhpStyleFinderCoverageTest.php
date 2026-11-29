<?php

declare(strict_types=1);

namespace Maatify\Eligibility\Tests\Unit;

use FilesystemIterator;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

final class PhpStyleFinderCoverageTest extends TestCase
{
    #[Test]
    public function theConfiguredPresetRejectsStyleViolationsInHiddenOwnedPhp(): void
    {
        $fixture = tempnam(sys_get_temp_dir(), 'eligibility-style-path-');
        self::assertIsString($fixture);
        self::assertTrue(unlink($fixture));
        self::assertTrue(mkdir($fixture));

        try {
            $repository = __DIR__ . '/../..';
            foreach (['src/.internal', 'tests', 'examples', 'tools', 'consumer-harness'] as $directory) {
                self::assertTrue(mkdir($fixture . '/' . $directory, recursive: true));
            }
            foreach (['.php-cs-fixer.dist.php', 'tools/php-source-directories.php', 'tools/php-lint.php'] as $file) {
                self::assertTrue(copy($repository . '/' . $file, $fixture . '/' . $file));
            }
            foreach (['src/.hidden.php', 'src/.internal/visible.php'] as $file) {
                self::assertNotFalse(file_put_contents($fixture . '/' . $file, "<?php\n\n\$answer=  42;\n"));
            }

            exec(sprintf(
                '%s %s 2>&1',
                escapeshellarg(PHP_BINARY),
                escapeshellarg($fixture . '/tools/php-lint.php'),
            ), $lintOutput, $lintExit);
            self::assertSame(0, $lintExit, implode("\n", $lintOutput));

            exec(sprintf(
                'cd %s && %s %s fix --dry-run --using-cache=no --format=json 2>/dev/null',
                escapeshellarg($fixture),
                escapeshellarg(PHP_BINARY),
                escapeshellarg($repository . '/vendor/bin/php-cs-fixer'),
            ), $styleOutput, $styleExit);
            $report = implode("\n", $styleOutput);
            self::assertSame(8, $styleExit, $report);
            $details = json_decode($report, true, flags: JSON_THROW_ON_ERROR);
            self::assertIsArray($details);
            $reportedFiles = $details['files'] ?? null;
            self::assertIsArray($reportedFiles);
            $paths = [];
            foreach ($reportedFiles as $reportedFile) {
                self::assertIsArray($reportedFile);
                $path = $reportedFile['name'] ?? null;
                self::assertIsString($path);
                $paths[] = $path;
            }
            self::assertEqualsCanonicalizing(['src/.hidden.php', 'src/.internal/visible.php'], $paths);
        } finally {
            $files = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($fixture, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST,
            );
            foreach ($files as $file) {
                if (!$file instanceof SplFileInfo) {
                    continue;
                }
                if ($file->isDir()) {
                    rmdir($file->getPathname());
                } else {
                    unlink($file->getPathname());
                }
            }
            rmdir($fixture);
        }
    }
}
