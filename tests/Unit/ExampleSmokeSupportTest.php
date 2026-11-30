<?php

declare(strict_types=1);

namespace Maatify\Eligibility\Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;

use function Maatify\Eligibility\Tools\smokeExampleInventory;
use function Maatify\Eligibility\Tools\smokeOutcome;
use function Maatify\Eligibility\Tools\smokeRemoveOwnedTree;
use function Maatify\Eligibility\Tools\smokeRunProcess;

require_once __DIR__ . '/../../tools/smoke-examples-support.php';

/**
 * Database- and network-independent checks of the example smoke helpers:
 * discovery, child-process output, cleanup of the isolated root, and the final
 * outcome.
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
    public function outcomeKeepsThePrimaryFailureWhenCleanupAlsoFails(): void
    {
        self::assertSame(
            ['code' => 1, 'errors' => ['first.php exited 1', 'Could not remove the isolated example root /tmp/root']],
            smokeOutcome('first.php exited 1', false, '/tmp/root'),
        );
    }

    #[Test]
    public function outcomeFailsAPassingRunWhoseCleanupFails(): void
    {
        self::assertSame(
            ['code' => 1, 'errors' => ['Could not remove the isolated example root /tmp/root']],
            smokeOutcome(null, false, '/tmp/root'),
        );
    }

    #[Test]
    public function outcomePassesOnlyWithoutFailureAndWithCleanup(): void
    {
        self::assertSame(['code' => 0, 'errors' => []], smokeOutcome(null, true, '/tmp/root'));
        self::assertSame(['code' => 1, 'errors' => ['schema failed']], smokeOutcome('schema failed', true, '/tmp/root'));
    }
}
