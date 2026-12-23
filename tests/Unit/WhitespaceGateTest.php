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
 * Runs tools/check-whitespace.sh against test-owned Git repositories, covering
 * each CI comparison context: a push or pull-request range, workflow_dispatch,
 * and the first push of a branch (all-zero base), including a root commit.
 * The main repository has a clean root, a commit adding a trailing-whitespace
 * defect, and a later clean commit; a second repository has a defective root.
 */
final class WhitespaceGateTest extends TestCase
{
    private string $repository;

    private string $clean;

    private string $defective;

    private string $cleanAfterDefect;

    private string $defectiveRootRepository;

    private string $defectiveRoot;

    protected function setUp(): void
    {
        $this->repository = sys_get_temp_dir() . '/eligibility-whitespace-' . bin2hex(random_bytes(6));
        self::assertTrue(mkdir($this->repository . '/tools', 0o777, true));
        $script = $this->repository . '/tools/check-whitespace.sh';
        self::assertTrue(copy(__DIR__ . '/../../tools/check-whitespace.sh', $script));
        self::assertTrue(chmod($script, 0o755));
        $this->git('init', '--quiet');
        self::assertNotFalse(file_put_contents($this->repository . '/clean.txt', "clean\n"));
        $this->clean = $this->commit('Clean fixture');
        self::assertNotFalse(file_put_contents($this->repository . '/defect.txt', "trailing space \n"));
        $this->defective = $this->commit('Committed whitespace defect');
        self::assertNotFalse(file_put_contents($this->repository . '/later.txt', "later\n"));
        $this->cleanAfterDefect = $this->commit('Later clean change');

        $this->defectiveRootRepository = $this->repository . '/root-repository';
        self::assertTrue(mkdir($this->defectiveRootRepository));
        $this->git('-C', $this->defectiveRootRepository, 'init', '--quiet');
        self::assertNotFalse(file_put_contents($this->defectiveRootRepository . '/defect.txt', "root trailing space \n"));
        $this->git('-C', $this->defectiveRootRepository, 'add', '--all');
        $this->git('-C', $this->defectiveRootRepository, '-c', 'user.name=Fixture', '-c', 'user.email=fixture@example.invalid', 'commit', '--quiet', '--no-gpg-sign', '-m', 'Defective root');
        $this->defectiveRoot = trim($this->git('-C', $this->defectiveRootRepository, 'rev-parse', 'HEAD'));
    }

    protected function tearDown(): void
    {
        $entries = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->repository, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($entries as $entry) {
            if ($entry instanceof SplFileInfo) {
                $entry->isDir() && !$entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
            }
        }

        rmdir($this->repository);
    }

    /**
     * @param list<string> $arguments Placeholders name the fixture commits; ZEROS is the all-zero push base.
     */
    #[Test]
    #[DataProvider('comparisonContexts')]
    public function enforcesTheComparisonContext(array $arguments, int $expectedExitCode, string $message): void
    {
        $workingDirectory = in_array('DEFECTIVE_ROOT', $arguments, true) ? $this->defectiveRootRepository : $this->repository;
        $arguments = array_map(
            fn(string $argument): string => match ($argument) {
                'CLEAN' => $this->clean,
                'DEFECTIVE' => $this->defective,
                'CLEAN_AFTER_DEFECT' => $this->cleanAfterDefect,
                'DEFECTIVE_ROOT' => $this->defectiveRoot,
                'ZEROS' => str_repeat('0', 40),
                default => $argument,
            },
            $arguments,
        );
        [$exitCode, $output] = $this->execute([$this->repository . '/tools/check-whitespace.sh', ...$arguments], $workingDirectory);

        self::assertSame($expectedExitCode, $exitCode, $output);
        self::assertStringContainsString($message, $output);
    }

    /** @return iterable<string, array{list<string>, int, string}> */
    public static function comparisonContexts(): iterable
    {
        yield 'push or pull request range with the defect' => [['CLEAN', 'DEFECTIVE'], 1, 'whitespace defects found in'];
        yield 'clean range' => [['CLEAN', 'CLEAN'], 0, 'Whitespace check passed for'];
        yield 'dispatch whole committed tree with the defect' => [['--tree', 'DEFECTIVE'], 1, 'whitespace defects found in the committed tree'];
        yield 'dispatch whole committed tree without the defect' => [['--tree', 'CLEAN'], 0, 'Whitespace check passed for the committed tree'];
        yield 'empty base no longer falls back to the clean working tree' => [['', 'DEFECTIVE'], 2, 'needs a non-empty <base> and <head>'];
        yield 'empty head' => [['CLEAN', ''], 2, 'needs a non-empty <base> and <head>'];
        yield 'tree without a commit' => [['--tree'], 2, '--tree requires exactly one commit'];
        yield 'range containing only a later clean commit' => [['DEFECTIVE', 'CLEAN_AFTER_DEFECT'], 0, 'Whitespace check passed for'];
        yield 'first push of a branch whose earlier commit added the defect' => [['ZEROS', 'CLEAN_AFTER_DEFECT'], 1, 'whitespace defects found in the committed tree'];
        yield 'first push of a defective root commit' => [['ZEROS', 'DEFECTIVE_ROOT'], 1, 'whitespace defects found in the committed tree'];
        yield 'first push of a clean root commit' => [['ZEROS', 'CLEAN'], 0, 'Whitespace check passed for the committed tree'];
    }

    private function commit(string $message): string
    {
        $this->git('add', '--all');
        $this->git('-c', 'user.name=Fixture', '-c', 'user.email=fixture@example.invalid', 'commit', '--quiet', '--no-gpg-sign', '-m', $message);

        return trim($this->git('rev-parse', 'HEAD'));
    }

    private function git(string ...$arguments): string
    {
        $arguments = array_values($arguments);
        $command = ($arguments[0] ?? null) === '-C' ? ['git', ...$arguments] : ['git', '-C', $this->repository, ...$arguments];
        [$exitCode, $output] = $this->execute($command);
        if ($exitCode !== 0) {
            throw new RuntimeException('git failed: ' . $output);
        }

        return $output;
    }

    /**
     * Runs the command in the fixture repository with standard error merged into the output.
     *
     * @param list<string> $command
     * @return array{int, string}
     */
    private function execute(array $command, ?string $workingDirectory = null): array
    {
        $environment = getenv();
        $environment['GIT_CONFIG_NOSYSTEM'] = '1';
        $environment['GIT_CONFIG_GLOBAL'] = '/dev/null';
        $process = proc_open(['sh', '-c', '"$@" 2>&1', 'sh', ...$command], [1 => ['pipe', 'w']], $pipes, $workingDirectory ?? $this->repository, $environment);
        if ($process === false) {
            throw new RuntimeException('Unable to start ' . $command[0]);
        }

        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);

        return [proc_close($process), $output === false ? '' : $output];
    }
}
