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
    public function theConfiguredFinderIncludesHiddenOwnedPhpFiles(): void
    {
        $fixture = tempnam(sys_get_temp_dir(), 'eligibility-style-path-');
        self::assertIsString($fixture);
        self::assertTrue(unlink($fixture));
        self::assertTrue(mkdir($fixture));

        try {
            $repository = __DIR__ . '/../..';
            foreach (['src/.internal', 'src/vendor', 'tests', 'examples', 'tools', 'consumer-harness'] as $directory) {
                self::assertTrue(mkdir($fixture . '/' . $directory, recursive: true));
            }
            foreach (['.php-cs-fixer.dist.php', 'tools/php-source-directories.php'] as $file) {
                self::assertTrue(copy($repository . '/' . $file, $fixture . '/' . $file));
            }
            foreach (['src/.hidden.php', 'src/.internal/visible.php', 'src/vendor/third-party.php'] as $file) {
                self::assertNotFalse(file_put_contents($fixture . '/' . $file, "<?php\n\n\$answer=  42;\n"));
            }

            $configuration = require $fixture . '/.php-cs-fixer.dist.php';
            self::assertInstanceOf(ConfigInterface::class, $configuration);
            $paths = [];
            foreach ($configuration->getFinder() as $file) {
                self::assertInstanceOf(SplFileInfo::class, $file);
                $paths[] = $file->getPathname();
            }
            self::assertContains($fixture . '/src/.hidden.php', $paths);
            self::assertContains($fixture . '/src/.internal/visible.php', $paths);
            self::assertNotContains($fixture . '/src/vendor/third-party.php', $paths);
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
