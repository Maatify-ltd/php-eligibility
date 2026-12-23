<?php

declare(strict_types=1);

namespace Maatify\Eligibility\Tests\Unit;

use FilesystemIterator;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Runs tools/resolve-latest-dependencies.sh in a test-owned directory with a
 * stub `composer update`. The real Composer edits the temporary manifest; the
 * stub records it and writes a lock file, so no network access is needed.
 */
final class LatestDependencyResolutionTest extends TestCase
{
    private const MANIFEST = '{"name": "fixture/package", "config": {"sort-packages": true, "platform": {"php": "8.4.27"}}}';

    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/eligibility-latest-' . bin2hex(random_bytes(6));
        self::assertTrue(mkdir($this->root . '/tools', 0o777, true));
        self::assertTrue(mkdir($this->root . '/bin'));
        $script = $this->root . '/tools/resolve-latest-dependencies.sh';
        self::assertTrue(copy(__DIR__ . '/../../tools/resolve-latest-dependencies.sh', $script));
        self::assertTrue(chmod($script, 0o755));
        self::assertNotFalse(file_put_contents($this->root . '/composer.json', self::MANIFEST));
    }

    protected function tearDown(): void
    {
        $entries = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->root, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($entries as $entry) {
            if ($entry instanceof SplFileInfo) {
                $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
            }
        }

        rmdir($this->root);
    }

    #[Test]
    public function resolvesWithoutThePlatformPinAndKeepsTheManifest(): void
    {
        [$exitCode, $output] = $this->resolve('{"packages": [{"name": "vendor/runtime", "version": "v1.2.0"}], "packages-dev": [{"name": "vendor/tool", "version": "3.0.0"}], "platform-overrides": []}');

        self::assertSame(0, $exitCode, $output);
        self::assertStringContainsString('LATEST_RESOLUTION_PHP=' . PHP_VERSION . ' PLATFORM_OVERRIDES=NONE', $output);
        self::assertStringContainsString('RESOLVED runtime vendor/runtime v1.2.0', $output);
        self::assertStringContainsString('RESOLVED dev vendor/tool 3.0.0', $output);
        $resolved = (string) file_get_contents($this->root . '/resolved-manifest');
        self::assertStringContainsString('sort-packages', $resolved);
        self::assertStringNotContainsString('8.4.27', $resolved);
        $this->assertWorkspaceUnchanged();
    }

    #[Test]
    public function rejectsAGraphResolvedOnAnEmulatedPlatform(): void
    {
        [$exitCode, $output] = $this->resolve('{"packages": [], "packages-dev": [], "platform-overrides": {"php": "8.4.27"}}');

        self::assertSame(1, $exitCode, $output);
        self::assertStringContainsString('uses an emulated platform: {"php":"8.4.27"}', $output);
        self::assertStringNotContainsString('LATEST_RESOLUTION_PHP', $output);
        $this->assertWorkspaceUnchanged();
    }

    #[Test]
    public function propagatesAFailedResolution(): void
    {
        [$exitCode, $output] = $this->resolve('{}', 7);

        self::assertSame(7, $exitCode, $output);
        self::assertStringNotContainsString('LATEST_RESOLUTION_PHP', $output);
        $this->assertWorkspaceUnchanged();
    }

    /** @return array{int, string} */
    private function resolve(string $lock, int $updateExitCode = 0): array
    {
        exec('command -v composer', $paths, $found);
        self::assertSame(0, $found, 'Composer is required.');
        $stub = "#!/usr/bin/env bash\nset -euo pipefail\n"
            . 'if [[ "$1" != update ]]; then exec ' . escapeshellarg($paths[0]) . " \"\$@\"; fi\n"
            . "cp \"\$COMPOSER\" resolved-manifest\n"
            . 'printf %s ' . escapeshellarg($lock) . " > \"\${COMPOSER%.json}.lock\"\n"
            . 'exit ' . $updateExitCode . "\n";
        self::assertNotFalse(file_put_contents($this->root . '/bin/composer', $stub));
        self::assertTrue(chmod($this->root . '/bin/composer', 0o755));

        exec(sprintf(
            'PATH=%s:%s:"$PATH" %s 2>&1',
            escapeshellarg($this->root . '/bin'),
            escapeshellarg(dirname(PHP_BINARY)),
            escapeshellarg($this->root . '/tools/resolve-latest-dependencies.sh'),
        ), $output, $exitCode);

        return [$exitCode, implode("\n", $output)];
    }

    private function assertWorkspaceUnchanged(): void
    {
        self::assertSame(self::MANIFEST, file_get_contents($this->root . '/composer.json'));
        self::assertFileDoesNotExist($this->root . '/composer.lock');
        self::assertSame([], glob($this->root . '/.composer-latest.*'));
    }
}
