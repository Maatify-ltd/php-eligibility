<?php

declare(strict_types=1);

namespace Maatify\Eligibility\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class PhpStyleSyntaxBoundaryTest extends TestCase
{
    #[Test]
    #[DataProvider('sources')]
    public function enforcesThePipeBoundaryOfTheStyleScope(string $source, bool $accepts): void
    {
        $fixture = tempnam(sys_get_temp_dir(), 'eligibility-style-');
        self::assertIsString($fixture);
        $phpFixture = $fixture . '.php';
        try {
            self::assertTrue(rename($fixture, $phpFixture));
            self::assertNotFalse(file_put_contents($phpFixture, "<?php\n\n" . $source . "\n"));
            exec(sprintf(
                '%s %s %s 2>&1',
                escapeshellarg(PHP_BINARY),
                escapeshellarg(__DIR__ . '/../../tools/php-lint.php'),
                escapeshellarg($phpFixture),
            ), $output, $exitCode);
            self::assertSame($accepts ? 0 : 1, $exitCode, implode("\n", $output));
        } finally {
            if (is_file($phpFixture)) {
                unlink($phpFixture);
            } elseif (is_file($fixture)) {
                unlink($fixture);
            }
        }
    }

    /** @return iterable<string, array{string, bool}> */
    public static function sources(): iterable
    {
        yield 'PHP 8.4 syntax with a pipe-like string and comment' => [
            '$label = \'|>\'; // The |> token is only described here.',
            true,
        ];
        yield 'unsupported pipe with conforming continuation' => [
            "\$result = \$source\n    |> trim(...);",
            false,
        ];
        yield 'unsupported pipe after a multiline comment' => [
            "\$result = \$source /* Normalize the value.\n    End of note. */ |> trim(...);",
            false,
        ];
        yield 'unsupported pipe with excess indentation' => [
            "\$result = \$source\n        |> trim(...);",
            false,
        ];
    }
}
