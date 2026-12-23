<?php

declare(strict_types=1);

namespace Maatify\Eligibility\Tests\Unit;

use FilesystemIterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

use function Maatify\Eligibility\Tools\publishedArtifactViolations;

require_once __DIR__ . '/../../tools/published-artifact-policy.php';

/** Applies the PAV policy to test-owned installed packages, without network access. */
final class PublishedArtifactPolicyTest extends TestCase
{
    private const SHA = '1111111111111111111111111111111111111111';

    private const OTHER_SHA = '2222222222222222222222222222222222222222';

    private string $workspace;

    protected function setUp(): void
    {
        $this->workspace = sys_get_temp_dir() . '/eligibility-pav-' . bin2hex(random_bytes(6));
        foreach (['qualified', 'installed'] as $tree) {
            self::assertTrue(mkdir($this->workspace . '/' . $tree . '/src', 0o777, true));
            self::assertNotFalse(file_put_contents($this->workspace . '/' . $tree . '/README.md', "# Package\n"));
            self::assertNotFalse(file_put_contents($this->workspace . '/' . $tree . '/src/A.php', "<?php\n"));
        }
    }

    protected function tearDown(): void
    {
        $entries = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->workspace, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($entries as $entry) {
            if ($entry instanceof SplFileInfo) {
                $entry->isDir() && !$entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
            }
        }
        rmdir($this->workspace);
    }

    #[Test]
    public function acceptsTheQualifiedDistribution(): void
    {
        self::assertSame([], $this->violations([]));
        self::assertSame([], $this->violations(['version' => 'v7.8.9-rc.2']));
    }

    /** @param array<string, mixed> $metadata */
    #[Test]
    #[DataProvider('invalidMetadata')]
    public function rejectsMetadataThatDoesNotProveTheQualifiedDistribution(array $metadata, string $violation): void
    {
        self::assertSame([$violation], $this->violations($metadata));
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function invalidMetadata(): iterable
    {
        yield 'other version' => [['version' => '7.8.9-rc.1'], 'installed version is "7.8.9-rc.1" instead of 7.8.9-rc.2'];
        yield 'source fallback' => [['installation-source' => 'source'], 'installation source is "source" instead of "dist"'];
        yield 'unknown mode' => [['installation-source' => null], 'installation source is null instead of "dist"'];
        yield 'other dist' => [['dist' => ['reference' => self::OTHER_SHA]], 'dist reference is "' . self::OTHER_SHA . '" instead of the qualified commit ' . self::SHA];
        yield 'missing dist reference' => [['dist' => ['type' => 'zip']], 'dist reference is null instead of the qualified commit ' . self::SHA];
        yield 'other source' => [['source' => ['reference' => self::OTHER_SHA]], 'source reference is "' . self::OTHER_SHA . '" instead of the qualified commit ' . self::SHA];
        yield 'other package' => [['name' => 'maatify/php-other'], 'installed.json must list maatify/php-eligibility exactly once'];
    }

    #[Test]
    public function rejectsEveryContentDifference(): void
    {
        self::assertTrue(unlink($this->workspace . '/installed/README.md'));
        self::assertNotFalse(file_put_contents($this->workspace . '/installed/src/A.php', "<?php\n\n"));
        self::assertNotFalse(file_put_contents($this->workspace . '/installed/.env', "SECRET=1\n"));

        self::assertSame([
            'missing from the published package: README.md',
            'differs from the qualified archive: src/A.php',
            'not part of the qualified archive: .env',
        ], $this->violations([]));
    }

    #[Test]
    public function rejectsASymbolicLinkInPlaceOfAFile(): void
    {
        self::assertTrue(unlink($this->workspace . '/installed/README.md'));
        self::assertTrue(symlink($this->workspace . '/qualified/README.md', $this->workspace . '/installed/README.md'));

        self::assertSame(['differs from the qualified archive: README.md'], $this->violations([]));
    }

    #[Test]
    public function rejectsUnreadableEvidence(): void
    {
        $violations = publishedArtifactViolations('{', '7.8.9-rc.2', self::SHA, $this->workspace . '/qualified', $this->workspace . '/installed');

        self::assertCount(1, $violations);
        self::assertStringStartsWith('installed.json is not valid JSON', $violations[0]);
    }

    /**
     * @param array<string, mixed> $metadata
     * @return list<string>
     */
    private function violations(array $metadata): array
    {
        $package = $metadata + [
            'name' => 'maatify/php-eligibility',
            'version' => '7.8.9-rc.2',
            'installation-source' => 'dist',
            'dist' => ['type' => 'zip', 'reference' => self::SHA],
            'source' => ['type' => 'git', 'reference' => self::SHA],
        ];

        return publishedArtifactViolations(
            json_encode(['packages' => [$package]], JSON_THROW_ON_ERROR),
            '7.8.9-rc.2',
            self::SHA,
            $this->workspace . '/qualified',
            $this->workspace . '/installed',
        );
    }
}
