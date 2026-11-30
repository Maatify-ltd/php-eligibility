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
 * Runs tools/check-whitespace.sh against a test-owned Git repository whose
 * second commit adds a trailing-whitespace defect, covering each CI comparison
 * context including workflow_dispatch, which has no comparison base.
 */
final class WhitespaceGateTest extends TestCase
{
    private string $repository;

    private string $clean;

    private string $defective;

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
     * @param list<string> $arguments Placeholders CLEAN and DEFECTIVE name the fixture commits.
     */
    #[Test]
    #[DataProvider('comparisonContexts')]
    public function enforcesTheComparisonContext(array $arguments, int $expectedExitCode, string $message): void
    {
        $arguments = array_map(
            fn(string $argument): string => match ($argument) {
                'CLEAN' => $this->clean,
                'DEFECTIVE' => $this->defective,
                default => $argument,
            },
            $arguments,
        );
        [$exitCode, $output] = $this->execute([$this->repository . '/tools/check-whitespace.sh', ...$arguments]);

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
    }

    private function commit(string $message): string
    {
        $this->git('add', '--all');
        $this->git('-c', 'user.name=Fixture', '-c', 'user.email=fixture@example.invalid', 'commit', '--quiet', '--no-gpg-sign', '-m', $message);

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
     * Runs the command in the fixture repository with standard error merged into the output.
     *
     * @param list<string> $command
     * @return array{int, string}
     */
    private function execute(array $command): array
    {
        $environment = getenv();
        $environment['GIT_CONFIG_NOSYSTEM'] = '1';
        $environment['GIT_CONFIG_GLOBAL'] = '/dev/null';
        $process = proc_open(['sh', '-c', '"$@" 2>&1', 'sh', ...$command], [1 => ['pipe', 'w']], $pipes, $this->repository, $environment);
        if ($process === false) {
            throw new RuntimeException('Unable to start ' . $command[0]);
        }

        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);

        return [proc_close($process), $output === false ? '' : $output];
    }
}
