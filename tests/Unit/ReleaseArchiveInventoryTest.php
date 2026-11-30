<?php

declare(strict_types=1);

namespace Maatify\Eligibility\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function Maatify\Eligibility\Tools\releaseArchiveInventory;

require_once __DIR__ . '/../../tools/release-archive-inventory.php';

/**
 * The distribution inventory policy that tools/check-release-archives.sh
 * compares against both archives.
 */
final class ReleaseArchiveInventoryTest extends TestCase
{
    private const string BLOB = '0123456789abcdef0123456789abcdef01234567';

    #[Test]
    public function keepsDistributableFilesAndOmitsDevelopmentPaths(): void
    {
        $result = releaseArchiveInventory([
            self::entry('src/Second.php'),
            self::entry('src/Example.php'),
            self::entry('examples/basic.php'),
            self::entry('schema/eligibility_rules.sql'),
            self::entry('docs/guides/USAGE_GUIDE.md'),
            self::entry('composer.json'),
            self::entry('bin/run', '100755'),
            self::entry('tests/.env'),
            self::entry('tools/check-release-archives.sh', '100755'),
            self::entry('docs/php-engineering-standards/STANDARDS_MANIFEST.md'),
            self::entry('.gitattributes'),
            self::entry('AGENTS.md'),
        ]);

        self::assertSame([], $result['violations']);
        self::assertSame([
            '100755 ' . self::BLOB . ' bin/run',
            '100644 ' . self::BLOB . ' composer.json',
            '100644 ' . self::BLOB . ' docs/guides/USAGE_GUIDE.md',
            '100644 ' . self::BLOB . ' examples/basic.php',
            '100644 ' . self::BLOB . ' schema/eligibility_rules.sql',
            '100644 ' . self::BLOB . ' src/Example.php',
            '100644 ' . self::BLOB . ' src/Second.php',
        ], $result['inventory']);
    }

    #[Test]
    #[DataProvider('prohibitedPaths')]
    public function failsClosedOnAProhibitedDistributionPath(string $path, string $reason): void
    {
        $result = releaseArchiveInventory([self::entry('README.md'), self::entry($path)]);

        self::assertSame([sprintf('prohibited distribution path: %s (%s)', $path, $reason)], $result['violations']);
    }

    /** @return iterable<string, array{string, string}> */
    public static function prohibitedPaths(): iterable
    {
        yield 'root environment file' => ['.env', 'environment file'];
        yield 'nested environment variant' => ['config/.env.production', 'environment file'];
        yield 'private key' => ['docs/keys/server.key', 'private key or keystore'];
        yield 'PEM file' => ['certs/fixture.pem', 'private key or keystore'];
        yield 'SSH key' => ['deploy/id_ed25519', 'private key or keystore'];
        yield 'Composer credentials' => ['auth.json', 'credential file'];
        yield 'nested credentials' => ['config/credentials.json', 'credential file'];
        yield 'lock file' => ['composer.lock', 'lock, local configuration, cache, or machine file'];
        yield 'local PHPUnit configuration' => ['phpunit.xml', 'lock, local configuration, cache, or machine file'];
        yield 'local override' => ['config/app.local.php', 'lock, local configuration, cache, or machine file'];
        yield 'vendor directory' => ['vendor/autoload.php', 'dependency, VCS, IDE, or cache directory'];
        yield 'IDE metadata' => ['.idea/workspace.xml', 'dependency, VCS, IDE, or cache directory'];
    }

    #[Test]
    public function rejectsDistributedPathsThatAreNotRegularFiles(): void
    {
        $symlink = releaseArchiveInventory([self::entry('src/Link.php', '120000')]);
        $submodule = releaseArchiveInventory(['160000 commit ' . self::BLOB . "\tlibs/dependency"]);

        self::assertSame(['distributed path is not a regular file: src/Link.php (mode 120000)'], $symlink['violations']);
        self::assertSame(['distributed path is not a regular file: libs/dependency (mode 160000)'], $submodule['violations']);
        self::assertSame([], $symlink['inventory']);
        self::assertSame([], $submodule['inventory']);
    }

    #[Test]
    public function rejectsAnUnrecognizedTreeEntry(): void
    {
        $result = releaseArchiveInventory(['commit ' . self::BLOB]);

        self::assertSame(['unrecognized tree entry: commit ' . self::BLOB], $result['violations']);
        self::assertSame([], $result['inventory']);
    }

    #[Test]
    public function rejectsPathsTheVerifierCannotCompareSafely(): void
    {
        $result = releaseArchiveInventory([self::entry('docs/with space.md')]);

        self::assertSame(['unsupported tracked path: docs/with space.md'], $result['violations']);
    }

    private static function entry(string $path, string $mode = '100644'): string
    {
        return sprintf("%s blob %s\t%s", $mode, self::BLOB, $path);
    }
}
