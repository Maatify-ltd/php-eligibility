<?php

declare(strict_types=1);

namespace Maatify\Eligibility\Tests\Unit;

use FilesystemIterator;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

use function Maatify\Eligibility\Tools\releaseArtifactConstraintRequiresPreRelease;
use function Maatify\Eligibility\Tools\releaseArtifactManifestViolations;
use function Maatify\Eligibility\Tools\releaseArtifactPresentationViolations;
use function Maatify\Eligibility\Tools\releaseArtifactTarget;

require_once __DIR__ . '/../../tools/release-artifact-policy.php';

/**
 * Applies the RAV presentation and Composer policy to an extracted artifact
 * tree built from the same test-owned fixture as the end-to-end verifier test.
 */
final class ReleaseArtifactPolicyTest extends TestCase
{
    private string $root;

    private string $target;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/eligibility-rav-policy-' . bin2hex(random_bytes(6));
        /** @var array{target: string, files: array<string, string>} $fixture */
        $fixture = require __DIR__ . '/../Fixtures/ReleaseArtifact/qualified-artifact.php';
        $this->target = $fixture['target'];
        foreach ($fixture['files'] as $path => $contents) {
            $this->write($path, $contents);
        }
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
    public function acceptsTheQualifiedArtifact(): void
    {
        self::assertSame([], $this->violations());
    }

    /**
     * @param array<string, array{string, string}> $edits
     * @param array<string, string> $files
     */
    #[Test]
    #[DataProvider('invalidStates')]
    public function rejectsEachInvalidQualificationState(array $edits, array $files, string $violation): void
    {
        foreach ($files as $path => $contents) {
            $this->write($path, $contents);
        }

        foreach ($edits as $path => [$search, $replace]) {
            $contents = file_get_contents($this->root . '/' . $path);
            self::assertIsString($contents);
            self::assertStringContainsString($search, $contents, 'Fixture edit anchor is missing.');
            $this->write($path, str_replace($search, $replace, $contents));
        }

        $violations = $this->violations();
        self::assertNotSame([], $violations);
        self::assertStringContainsString($violation, implode("\n", $violations));
    }

    /**
     * States that change only the distributed file set are covered by the
     * end-to-end verifier test.
     *
     * @return iterable<string, array{array<string, array{string, string}>, array<string, string>, string}>
     */
    public static function invalidStates(): iterable
    {
        /** @var array{invalidStates: array<string, array{edits?: array<string, array{string, string}>, files?: array<string, string>, violation: string, endToEnd: bool, archiveOnly?: bool}>} $fixture */
        $fixture = require __DIR__ . '/../Fixtures/ReleaseArtifact/qualified-artifact.php';
        foreach ($fixture['invalidStates'] as $name => $state) {
            if (!($state['archiveOnly'] ?? false)) {
                yield $name => [$state['edits'] ?? [], $state['files'] ?? [], $state['violation']];
            }
        }
    }

    #[Test]
    public function checksInstallCommandsInEveryConsumerDocument(): void
    {
        $this->write('docs/guides/USAGE_GUIDE.md', "Run `composer require maatify/php-eligibility:7.8.9-rc.1@RC`.\n");
        $this->write('examples/install.php', "<?php\n\n// composer require maatify/php-eligibility:^7.0\n");

        $violations = implode("\n", $this->violations());

        self::assertStringContainsString('docs/guides/USAGE_GUIDE.md:1 install command requests maatify/php-eligibility:7.8.9-rc.1@RC', $violations);
        self::assertStringContainsString('examples/install.php:3 install command requests maatify/php-eligibility:^7.0', $violations);
    }

    #[Test]
    public function acceptsAStableTargetWithoutAStabilityFlag(): void
    {
        self::assertSame(['version' => '7.8.9', 'stabilityFlag' => '', 'label' => 'Stable target'], releaseArtifactTarget('7.8.9'));
    }

    #[Test]
    #[DataProvider('inexactTargets')]
    public function rejectsAnInexactTarget(string $target): void
    {
        $this->expectException(InvalidArgumentException::class);
        releaseArtifactTarget($target);
    }

    /** @return iterable<string, array{string}> */
    public static function inexactTargets(): iterable
    {
        yield 'prefixed' => ['v7.8.9-rc.2'];
        yield 'missing dot in pre-release' => ['7.8.9-rc2'];
        yield 'range' => ['^7.8'];
        yield 'leading zero' => ['07.8.9'];
        yield 'stability flag' => ['7.8.9-rc.2@RC'];
        yield 'build metadata' => ['7.8.9+build.1'];
        yield 'unsupported pre-release label' => ['7.8.9-dev.1'];
    }

    /** @return list<string> */
    private function violations(): array
    {
        return [
            ...releaseArtifactManifestViolations($this->target, $this->root),
            ...releaseArtifactPresentationViolations($this->target, $this->root),
        ];
    }

    private function write(string $path, string $contents): void
    {
        $file = $this->root . '/' . $path;
        if (!is_dir(dirname($file))) {
            self::assertTrue(mkdir(dirname($file), 0o777, true));
        }

        self::assertNotFalse(file_put_contents($file, $contents));
    }

    #[Test]
    #[DataProvider('dependencyConstraints')]
    public function recognizesPreReleaseConstraintsWithAndWithoutASeparator(string $constraint, bool $expected): void
    {
        self::assertSame($expected, releaseArtifactConstraintRequiresPreRelease($constraint));
    }

    /** @return iterable<string, array{string, bool}> */
    public static function dependencyConstraints(): iterable
    {
        foreach (['1.0.0-RC1', '1.0.0RC1', '1.0.0beta2', '1.0.0.alpha3', '^1.0@dev', 'dev-main', '^1.0 || 2.0.0RC1'] as $constraint) {
            yield $constraint => [$constraint, true];
        }
        foreach (['^1.2', '>=8.4 <9.0', '1.2.3 - 1.4', '~1.2.3', '*'] as $constraint) {
            yield $constraint => [$constraint, false];
        }
    }
}
