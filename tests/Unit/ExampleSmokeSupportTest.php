<?php

declare(strict_types=1);

namespace Maatify\Eligibility\Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use UnexpectedValueException;

use function Maatify\Eligibility\Tools\smokeCleanupFailure;
use function Maatify\Eligibility\Tools\smokeExampleFailure;
use function Maatify\Eligibility\Tools\smokeExampleInventory;
use function Maatify\Eligibility\Tools\smokeFollowUp;
use function Maatify\Eligibility\Tools\smokeOutcome;
use function Maatify\Eligibility\Tools\smokeRemoveOwnedTree;
use function Maatify\Eligibility\Tools\smokeRunProcess;

require_once __DIR__ . '/../../tools/smoke-examples-support.php';

/**
 * Database- and network-independent checks of the example smoke helpers:
 * discovery, child-process output and its failed waits or reads, per-example
 * failures, follow-up steps after a failure, cleanup of the isolated root, and
 * the final outcome. Failed waits and reads are injected. The check of a tree
 * that cannot be deleted uses directory permissions and is skipped for root.
 */
final class ExampleSmokeSupportTest extends TestCase
{
    private string $workspace;

    protected function setUp(): void
    {
        $this->workspace = sys_get_temp_dir() . '/eligibility-smoke-support-' . bin2hex(random_bytes(6));
        self::assertTrue(mkdir($this->workspace . '/examples', 0o700, true));
    }

    protected function tearDown(): void
    {
        if (is_dir($this->workspace . '/locked')) {
            chmod($this->workspace . '/locked', 0o700);
        }

        self::assertTrue(smokeRemoveOwnedTree($this->workspace));
    }

    #[Test]
    public function inventoryListsTheSourceExamplesInOrder(): void
    {
        self::assertNotFalse(file_put_contents($this->workspace . '/examples/second.php', "<?php\n"));
        self::assertNotFalse(file_put_contents($this->workspace . '/examples/first.php', "<?php\n"));
        self::assertNotFalse(file_put_contents($this->workspace . '/examples/notes.md', "notes\n"));

        self::assertSame(['first.php', 'second.php'], smokeExampleInventory($this->workspace . '/examples'));
    }

    #[Test]
    public function inventoryRejectsAnEmptyExampleDirectory(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('No runnable example was found');

        smokeExampleInventory($this->workspace . '/examples');
    }

    #[Test]
    public function inventoryRejectsAMissingExampleDirectory(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Could not discover examples');

        smokeExampleInventory($this->workspace . '/missing');
    }

    #[Test]
    public function processOutputDrainsBothPipesWithoutBlocking(): void
    {
        // Writing a large standard error before standard output blocks a
        // reader that drains standard output to the end first.
        $result = smokeRunProcess([
            PHP_BINARY,
            '-r',
            'fwrite(STDERR, str_repeat("e", 1048576)); fwrite(STDOUT, str_repeat("o", 1048576)); exit(3);',
        ], $this->workspace);

        self::assertSame(3, $result['code']);
        self::assertSame(1048576, substr_count($result['output'], 'e'));
        self::assertSame(1048576, substr_count($result['output'], 'o'));
    }

    #[Test]
    public function removalReportsATreeItCouldNotDelete(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            self::markTestSkipped('Directory permissions do not restrict root.');
        }

        $locked = $this->workspace . '/locked';
        self::assertTrue(mkdir($locked));
        self::assertNotFalse(file_put_contents($locked . '/kept.txt', "kept\n"));
        self::assertTrue(chmod($locked, 0o500));

        self::assertFalse(smokeRemoveOwnedTree($this->workspace));
        self::assertFileExists($locked . '/kept.txt');
    }

    #[Test]
    public function removalDeletesAnOwnedTree(): void
    {
        $owned = $this->workspace . '/owned';
        self::assertTrue(mkdir($owned . '/nested', 0o700, true));
        self::assertNotFalse(file_put_contents($owned . '/nested/file.txt', "file\n"));

        self::assertTrue(smokeRemoveOwnedTree($owned));
        self::assertDirectoryDoesNotExist($owned);
    }

    #[Test]
    public function processFailsClosedOnAReadErrorAndReapsTheChild(): void
    {
        $started = microtime(true);
        // Reads succeed until the child has reported its process id, then fail.
        $seen = '';
        $read = static function ($pipe) use (&$seen): string|false {
            if (!is_resource($pipe) || str_contains($seen, PHP_EOL)) {
                return false;
            }

            $chunk = fread($pipe, 65536);
            $seen .= $chunk === false ? '' : $chunk;

            return $chunk;
        };

        $failure = null;
        try {
            smokeRunProcess([PHP_BINARY, '-r', 'echo getmypid(), PHP_EOL; flush(); sleep(30);'], $this->workspace, null, $read);
        } catch (RuntimeException $caught) {
            $failure = $caught;
        }

        self::assertNotNull($failure, 'A failed read did not fail the run.');
        self::assertStringStartsWith('Could not read the output of ' . PHP_BINARY, $failure->getMessage());
        $this->assertReaped($this->childPid($failure->getMessage()));

        self::assertLessThan(10.0, microtime(true) - $started);
    }

    #[Test]
    public function processFailsClosedOnAWaitErrorAndReapsTheChild(): void
    {
        $started = microtime(true);
        $pidFile = $this->workspace . '/child.pid';
        $wait = static function (array $streams) use ($pidFile): false {
            for ($attempt = 0; $attempt < 100 && (!is_file($pidFile) || file_get_contents($pidFile) === ''); $attempt++) {
                usleep(50000);
            }

            return false;
        };

        $failure = null;
        try {
            smokeRunProcess([PHP_BINARY, '-r', 'file_put_contents(' . var_export($pidFile, true) . ', getmypid()); sleep(30);'], $this->workspace, $wait);
        } catch (RuntimeException $caught) {
            $failure = $caught;
        }

        self::assertNotNull($failure, 'A failed wait did not fail the run.');
        self::assertStringStartsWith('Could not wait for the output of ' . PHP_BINARY, $failure->getMessage());
        $pid = file_get_contents($pidFile);
        self::assertIsString($pid);
        $this->assertReaped((int) $pid);

        self::assertLessThan(10.0, microtime(true) - $started);
    }

    #[Test]
    public function exampleFailureReportsANonzeroExitWithItsOutput(): void
    {
        self::assertSame("first.php exited 3\nboom", smokeExampleFailure('first.php', ['code' => 3, 'output' => 'boom']));
    }

    #[Test]
    public function exampleFailureReportsASkipInCanonicalMode(): void
    {
        self::assertSame(
            'first.php unexpectedly emitted SKIP in canonical smoke mode.',
            smokeExampleFailure('first.php', ['code' => 0, 'output' => "ok\nSKIP: no database\n"]),
        );
    }

    #[Test]
    public function exampleFailureIsNullForAPassingRun(): void
    {
        self::assertNull(smokeExampleFailure('first.php', ['code' => 0, 'output' => "ok\n"]));
    }

    #[Test]
    public function followUpFailureIsAppendedToAnEarlierFailure(): void
    {
        $failure = smokeFollowUp('first.php exited 1', static function (): void {
            throw new RuntimeException('state cleanup failed');
        }, 'Clearing the example state after first.php');

        self::assertSame(
            "first.php exited 1\nClearing the example state after first.php also failed: RuntimeException: state cleanup failed",
            $failure,
        );
    }

    #[Test]
    public function followUpFailureIsThrownWithoutAnEarlierFailure(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('state cleanup failed');

        smokeFollowUp(null, static function (): void {
            throw new RuntimeException('state cleanup failed');
        }, 'Clearing the example state after first.php');
    }

    #[Test]
    public function successfulFollowUpKeepsTheEarlierResult(): void
    {
        $ran = 0;
        $followUp = static function () use (&$ran): void {
            $ran++;
        };

        self::assertSame('first.php exited 1', smokeFollowUp('first.php exited 1', $followUp, 'Clearing'));
        self::assertNull(smokeFollowUp(null, $followUp, 'Clearing'));
        self::assertSame(2, $ran);
    }

    #[Test]
    public function throwingCleanupIsReportedWithoutHidingThePrimaryFailure(): void
    {
        $cleanup = smokeCleanupFailure(static function (): bool {
            throw new UnexpectedValueException('Failed to open directory: Permission denied');
        }, '/tmp/root');

        self::assertSame(
            ['code' => 1, 'errors' => [
                'first.php exited 1',
                'Could not remove the isolated example root /tmp/root: UnexpectedValueException: Failed to open directory: Permission denied',
            ]],
            smokeOutcome('first.php exited 1', $cleanup),
        );
    }

    #[Test]
    public function failedCleanupKeepsThePrimaryFailureFirst(): void
    {
        self::assertSame(
            ['code' => 1, 'errors' => ['first.php exited 1', 'Could not remove the isolated example root /tmp/root']],
            smokeOutcome('first.php exited 1', smokeCleanupFailure(static fn(): bool => false, '/tmp/root')),
        );
    }

    #[Test]
    public function failedCleanupFailsAPassingRun(): void
    {
        self::assertSame(
            ['code' => 1, 'errors' => ['Could not remove the isolated example root /tmp/root']],
            smokeOutcome(null, smokeCleanupFailure(static fn(): bool => false, '/tmp/root')),
        );
    }

    #[Test]
    public function outcomePassesOnlyWithoutFailureAndWithCleanup(): void
    {
        self::assertNull(smokeCleanupFailure(static fn(): bool => true, '/tmp/root'));
        self::assertSame(['code' => 0, 'errors' => []], smokeOutcome(null, null));
        self::assertSame(['code' => 1, 'errors' => ['schema failed']], smokeOutcome('schema failed', null));
    }

    private function childPid(string $diagnostic): int
    {
        self::assertSame(1, preg_match('/\n(\d+)\n/', $diagnostic, $match), $diagnostic);

        return (int) ($match[1] ?? 0);
    }

    private function assertReaped(int $pid): void
    {
        self::assertGreaterThan(0, $pid);
        exec('kill -0 ' . $pid . ' 2>/dev/null', $output, $status);
        self::assertNotSame(0, $status, 'The child process ' . $pid . ' is still running.');
    }
}
