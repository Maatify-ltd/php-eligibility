<?php

declare(strict_types=1);

namespace Maatify\Eligibility\Tests\Unit;

use FilesystemIterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;

/**
 * Exercises tools/check-release-archives.sh end to end on a deterministic,
 * test-owned Git repository. Each rejected specimen is a committed tree, so
 * every archived file equals its blob. A presentation or Composer specimen is
 * rejected after the structural checks pass; a distribution-set specimen is
 * rejected for the missing file after the remaining files match; a prohibited
 * path is rejected before any archive is built.
 */
final class ReleaseArtifactVerificationTest extends TestCase
{
    private string $workspace;

    private string $repository;

    private string $temporary;

    private string $target;

    protected function setUp(): void
    {
        $this->workspace = sys_get_temp_dir() . '/eligibility-rav-' . bin2hex(random_bytes(6));
        $this->repository = $this->workspace . '/repository';
        $this->temporary = $this->workspace . '/tmp';
        self::assertTrue(mkdir($this->temporary, 0o777, true));

        /** @var array{target: string, files: array<string, string>} $fixture */
        $fixture = require __DIR__ . '/../Fixtures/ReleaseArtifact/qualified-artifact.php';
        $this->target = $fixture['target'];
        foreach ($fixture['files'] as $path => $contents) {
            $this->write($path, $contents);
        }

        self::assertTrue(mkdir($this->repository . '/tools'));
        foreach (['check-release-archives.sh', 'release-archive-inventory.php', 'release-artifact-policy.php'] as $tool) {
            $source = __DIR__ . '/../../tools/' . $tool;
            $copy = $this->repository . '/tools/' . $tool;
            self::assertTrue(copy($source, $copy));
            self::assertTrue(chmod($copy, fileperms($source) & 0o777));
        }

        $this->git('init', '--quiet');
        $this->commit('Qualified fixture');
    }

    protected function tearDown(): void
    {
        if (!is_dir($this->workspace)) {
            return;
        }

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
    public function acceptsTheQualifiedArtifactForItsExactTargetAndCommit(): void
    {
        $sha = $this->head();
        [$exitCode, $output] = $this->verify('--rav', $this->target, $sha);

        self::assertSame(0, $exitCode, $output);
        self::assertStringContainsString(sprintf('git archive mechanical RAV checks PASS for target %s at %s', $this->target, $sha), $output);
        self::assertStringContainsString(sprintf('composer archive mechanical RAV checks PASS for target %s at %s', $this->target, $sha), $output);
        self::assertStringContainsString(
            sprintf('Release artifact mechanical checks PASS: target %s, commit %s', $this->target, $sha),
            $output,
        );
        self::assertStringNotContainsString('Release Artifact Verification PASS', $output);
        self::assertStringContainsString('Release Artifact Verification is not complete: Lead semantic review', $output);
        self::assertSame(2, preg_match_all('/^(?:git|composer) archive SHA-256 [0-9a-f]{64}$/m', $output));
        preg_match_all('/^(RP-[A-Z-]+) (.+)$/m', $output, $coverage);
        self::assertSame([
            'RP-MANIFEST' => 'A=PASS',
            'RP-FILES' => 'A=PASS',
            'RP-DIST' => 'A=PASS',
            'RP-CL-STRUCT' => 'A=PASS',
            'RP-ID-TARGET' => 'A=PASS B=LEAD-REVIEW-REQUIRED',
            'RP-INSTALL' => 'A=PASS B=LEAD-REVIEW-REQUIRED',
            'RP-SEC-LIFECYCLE' => 'A=PASS B=LEAD-REVIEW-REQUIRED',
            'RP-NO-FALSE-PUB' => 'B=LEAD-REVIEW-REQUIRED',
            'RP-TIME-SCOPE' => 'B=LEAD-REVIEW-REQUIRED',
            'RP-CL-SEMANTIC' => 'B=LEAD-REVIEW-REQUIRED',
        ], array_combine($coverage[1], $coverage[2]));
        $this->assertCleanedUp();
    }

    #[Test]
    public function keepsTheExecutableModeOfADistributedFile(): void
    {
        $this->write('bin/run', "#!/bin/sh\necho run\n");
        self::assertTrue(chmod($this->repository . '/bin/run', 0o755));
        $sha = $this->commit('Executable distributed file');
        self::assertStringStartsWith('100755 ', $this->git('ls-tree', $sha, 'bin/run'));

        [$exitCode, $output] = $this->verify('--rav', $this->target, $sha);

        self::assertSame(0, $exitCode, $output);
        self::assertStringContainsString(sprintf('composer archive PASS for %s (17 files, 2 runtime files)', $sha), $output);
        $this->assertCleanedUp();
    }

    #[Test]
    public function structuralModeDoesNotApplyTheTargetPresentation(): void
    {
        $this->write('README.md', "# No target identity\n");
        $sha = $this->commit('Untargeted presentation');

        [$exitCode, $output] = $this->verify($sha);

        self::assertSame(0, $exitCode, $output);
        self::assertStringContainsString(sprintf('composer archive PASS for %s', $sha), $output);
        self::assertStringNotContainsString('RAV', $output);
        $this->assertCleanedUp();
    }

    /**
     * @param array<string, array{string, string}> $edits Replacements keyed by path.
     * @param array<string, string> $files New files keyed by path.
     */
    #[Test]
    #[DataProvider('invalidQualificationStates')]
    public function rejectsEachCommittedInvalidQualificationStateForItsOwnReason(array $edits, array $files, string $violation): void
    {
        foreach ($edits as $path => [$search, $replace]) {
            $contents = $this->read($path);
            self::assertStringContainsString($search, $contents, 'Fixture edit anchor is missing.');
            $this->write($path, str_replace($search, $replace, $contents));
        }

        foreach ($files as $path => $contents) {
            $this->write($path, $contents);
        }

        $sha = $this->commit('Invalid qualification state');
        [$exitCode, $output] = $this->verify('--rav', $this->target, $sha);

        self::assertSame(1, $exitCode, $output);
        self::assertStringContainsString($violation, $output);
        self::assertStringNotContainsString('mechanical checks PASS', $output);
        self::assertStringNotContainsString('A=PASS', $output);
        if (str_starts_with($violation, 'prohibited distribution path:')) {
            // The inventory fails closed before any archive is built.
            self::assertStringNotContainsString('archived files equal their blobs', $output);
        } elseif (preg_match('/\Amissing from (git|composer) archive: /', $violation, $producer) === 1) {
            // Every remaining archived file still equals its blob; only the file set is wrong.
            self::assertMatchesRegularExpression(
                sprintf('/^%s archive: [0-9]+ archived files equal their blobs in %s$/m', $producer[1], $sha),
                $output,
            );
        } else {
            self::assertStringContainsString(sprintf('git archive PASS for %s', $sha), $output);
        }

        $this->assertCleanedUp();
    }

    /** @return iterable<string, array{array<string, array{string, string}>, array<string, string>, string}> */
    public static function invalidQualificationStates(): iterable
    {
        /** @var array{invalidStates: array<string, array{edits?: array<string, array{string, string}>, files?: array<string, string>, violation: string, endToEnd: bool}>} $fixture */
        $fixture = require __DIR__ . '/../Fixtures/ReleaseArtifact/qualified-artifact.php';
        foreach ($fixture['invalidStates'] as $name => $state) {
            if ($state['endToEnd']) {
                yield $name => [$state['edits'] ?? [], $state['files'] ?? [], $state['violation']];
            }
        }
    }

    #[Test]
    public function rejectsAnotherTargetForTheSameArtifact(): void
    {
        [$exitCode, $output] = $this->verify('--rav', '7.8.9-rc.3', $this->head());

        self::assertSame(1, $exitCode, $output);
        self::assertStringContainsString('must identify the artifact with "**Release artifact target:** `7.8.9-rc.3`', $output);
        $this->assertCleanedUp();
    }

    #[Test]
    public function rejectsAnArchiveThatOmitsARequiredReleaseFile(): void
    {
        $this->write('.gitattributes', $this->read('.gitattributes') . "/SECURITY.md export-ignore\n");
        [$exitCode, $output] = $this->verify('--rav', $this->target, $this->commit('Exclude SECURITY.md'));

        self::assertSame(1, $exitCode, $output);
        self::assertStringContainsString('git archive missing SECURITY.md', $output);
        $this->assertCleanedUp();
    }

    /**
     * @param list<string> $arguments
     */
    #[Test]
    #[DataProvider('invalidInvocations')]
    public function rejectsAnInexactInvocationBeforeBuildingArchives(array $arguments, int $expectedExitCode, string $message): void
    {
        $arguments = array_map(fn(string $argument): string => $argument === 'HEAD_SHA' ? $this->head() : $argument, $arguments);
        [$exitCode, $output] = $this->verify(...$arguments);

        self::assertSame($expectedExitCode, $exitCode, $output);
        self::assertStringContainsString($message, $output);
        self::assertStringNotContainsString('archive PASS', $output);
        $this->assertCleanedUp();
    }

    /** @return iterable<string, array{list<string>, int, string}> */
    public static function invalidInvocations(): iterable
    {
        yield 'missing commit' => [['--rav', '7.8.9-rc.2'], 2, 'Usage:'];
        yield 'missing target and commit' => [['--rav'], 2, 'Usage:'];
        yield 'abbreviated commit' => [['--rav', '7.8.9-rc.2', 'HEAD'], 2, 'full 40-character lowercase commit SHA'];
        yield 'prefixed target' => [['--rav', 'v7.8.9-rc.2', 'HEAD_SHA'], 2, 'exact SemVer version'];
        yield 'non-SemVer pre-release' => [['--rav', '7.8.9-rc2', 'HEAD_SHA'], 2, 'exact SemVer version'];
        yield 'version range' => [['--rav', '^7.8', 'HEAD_SHA'], 2, 'exact SemVer version'];
        yield 'unknown commit' => [['--rav', '7.8.9-rc.2', str_repeat('a', 40)], 1, 'is not a commit object'];
        yield 'unknown option' => [['--qualify-rc3'], 2, 'Usage:'];
    }

    private function write(string $path, string $contents): void
    {
        $file = $this->repository . '/' . $path;
        if (!is_dir(dirname($file))) {
            self::assertTrue(mkdir(dirname($file), 0o777, true));
        }

        self::assertNotFalse(file_put_contents($file, $contents));
    }

    private function read(string $path): string
    {
        $contents = file_get_contents($this->repository . '/' . $path);
        self::assertIsString($contents);

        return $contents;
    }

    private function commit(string $message): string
    {
        $this->git('add', '--all');
        $this->git('-c', 'user.name=Fixture', '-c', 'user.email=fixture@example.invalid', 'commit', '--quiet', '--no-gpg-sign', '-m', $message);

        return $this->head();
    }

    private function head(): string
    {
        return trim($this->git('rev-parse', 'HEAD'));
    }

    private function git(string ...$arguments): string
    {
        [$exitCode, $output] = $this->execute(['git', '-C', $this->repository, ...array_values($arguments)]);
        if ($exitCode !== 0) {
            throw new RuntimeException('git failed: ' . $output);
        }

        return $output;
    }

    /**
     * @return array{int, string}
     */
    private function verify(string ...$arguments): array
    {
        return $this->execute([$this->repository . '/tools/check-release-archives.sh', ...array_values($arguments)]);
    }

    /**
     * Runs the command with standard error merged into the captured output.
     *
     * @param list<string> $command
     * @return array{int, string}
     */
    private function execute(array $command): array
    {
        $environment = getenv();
        $environment['TMPDIR'] = $this->temporary;
        $environment['GIT_CONFIG_NOSYSTEM'] = '1';
        $environment['GIT_CONFIG_GLOBAL'] = '/dev/null';
        $environment['COMPOSER_NO_INTERACTION'] = '1';
        $process = proc_open(['sh', '-c', '"$@" 2>&1', 'sh', ...$command], [1 => ['pipe', 'w']], $pipes, $this->repository, $environment);
        if ($process === false) {
            throw new RuntimeException('Unable to start ' . $command[0]);
        }

        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);

        return [proc_close($process), $output === false ? '' : $output];
    }

    private function assertCleanedUp(): void
    {
        self::assertSame([], array_values(array_diff(scandir($this->temporary) ?: [], ['.', '..'])), 'Verifier left temporary files.');
        $worktrees = substr_count($this->git('worktree', 'list', '--porcelain'), "worktree ");
        self::assertSame(1, $worktrees, 'Verifier left a Git worktree.');
    }
}
