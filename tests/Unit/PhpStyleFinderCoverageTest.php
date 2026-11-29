<?php

declare(strict_types=1);

namespace Maatify\Eligibility\Tests\Unit;

use FilesystemIterator;
use PhpCsFixer\ConfigInterface;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

final class PhpStyleFinderCoverageTest extends TestCase
{
    #[Test]
    public function lintAndFormatterDiscoverTheSameOwnedPhpFiles(): void
    {
        $temporaryPath = tempnam(sys_get_temp_dir(), 'eligibility-style-path-');
        self::assertIsString($temporaryPath);
        self::assertTrue(unlink($temporaryPath));
        self::assertTrue(mkdir($temporaryPath));
        $fixture = realpath($temporaryPath);
        self::assertIsString($fixture);

        try {
            $repository = __DIR__ . '/../..';
            foreach (['src/.internal', 'src/nested/vendor/lib', 'src/nested/.git', 'tests', 'examples', 'tools', 'consumer-harness'] as $directory) {
                self::assertTrue(mkdir($fixture . '/' . $directory, recursive: true));
            }
            $configurationFiles = ['.php-cs-fixer.dist.php', 'tools/php-source-directories.php', 'tools/php-lint.php'];
            foreach ($configurationFiles as $file) {
                self::assertTrue(copy($repository . '/' . $file, $fixture . '/' . $file));
            }
            $ownedFiles = ['src/ordinary.php', 'src/.hidden.php', 'src/.internal/visible.php'];
            foreach ($ownedFiles as $file) {
                self::assertNotFalse(file_put_contents($fixture . '/' . $file, "<?php\n\n\$answer = 42;\n"));
            }
            self::assertNotFalse(file_put_contents($fixture . '/src/nested/vendor/lib/pipe.php', "<?php\n\n\$answer = '42' |> trim(...);\n"));
            self::assertNotFalse(file_put_contents($fixture . '/src/nested/vendor/lib/invalid.php', "<?php\nfunction broken(\n"));
            self::assertNotFalse(file_put_contents($fixture . '/src/nested/.git/not-source.php', "<?php\nfunction broken(\n"));

            $lint = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($fixture . '/tools/php-lint.php');
            exec($lint . ' 2>&1', $output, $status);
            self::assertSame(0, $status, implode("\n", $output));

            exec($lint . ' --list-files 2>&1', $lintPaths, $listStatus);
            self::assertSame(0, $listStatus, implode("\n", $lintPaths));

            $configuration = require $fixture . '/.php-cs-fixer.dist.php';
            self::assertInstanceOf(ConfigInterface::class, $configuration);
            $formatterPaths = [];
            foreach ($configuration->getFinder() as $file) {
                self::assertInstanceOf(SplFileInfo::class, $file);
                $formatterPaths[] = $file->getPathname();
            }

            $expected = array_map(static fn(string $file): string => $fixture . '/' . $file, [...$configurationFiles, ...$ownedFiles]);
            self::assertEqualsCanonicalizing($expected, $lintPaths);
            self::assertEqualsCanonicalizing($lintPaths, $formatterPaths);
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
