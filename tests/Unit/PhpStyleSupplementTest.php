<?php

declare(strict_types=1);

namespace Maatify\Eligibility\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Runs fixtures for each PER Coding Style 3.1 obligation that the `@PER-CS3x0`
 * preset does not verify through tools/php-style-supplement.php, the entry
 * point that `composer check:style` runs. The conforming fixtures are files in
 * the style scope, so the same composed command also runs PHP-CS-Fixer on it
 * with the repository configuration and shows that the supplement and the
 * preset do not conflict. Every fixture parses on PHP 8.4.
 */
final class PhpStyleSupplementTest extends TestCase
{
    #[Test]
    public function acceptsTheConformingFixturesInTheComposedStyleScope(): void
    {
        $fixtures = glob(__DIR__ . '/../Fixtures/PerCs31/*.php') ?: [];
        self::assertCount(3, $fixtures);
        // The style command's own file discovery, run in a separate process.
        [$listExitCode, $listing] = $this->execute([PHP_BINARY, __DIR__ . '/../../tools/php-lint.php', '--list-files']);
        self::assertSame(0, $listExitCode, $listing);
        $scope = array_map(static fn(string $file): string|false => realpath($file), explode("\n", trim($listing)));
        foreach ($fixtures as $fixture) {
            $path = realpath($fixture);
            self::assertIsString($path);
            self::assertContains($path, $scope, 'composer check:style must run PHP-CS-Fixer on every conforming fixture.');

            [$exitCode, $output] = $this->execute([PHP_BINARY, __DIR__ . '/../../tools/php-style-supplement.php', $path]);
            self::assertSame(0, $exitCode, $output);
        }
    }

    /**
     * Conforming forms that the supplement must not report; kept as strings
     * because they are not useful as analysed repository code.
     */
    #[Test]
    #[DataProvider('supplementOnlyConformingSources')]
    public function doesNotReportConformingForms(string $source): void
    {
        $this->withFixture($source, function (string $file): void {
            [$exitCode, $output] = $this->execute([PHP_BINARY, __DIR__ . '/../../tools/php-style-supplement.php', $file]);
            self::assertSame(0, $exitCode, $output);
        });
    }

    /** @return iterable<string, array{string}> */
    public static function supplementOnlyConformingSources(): iterable
    {
        yield 'empty closure with use cannot become an arrow function (7)' => ["\$noOp = function () use (\$a) {};"];
        yield 'fall-through comment "fallthrough" (5.2)' => ["switch (\$x) {\n    case 1:\n        \$x++;\n        // fallthrough\n    default:\n        break;\n}"];
        yield 'fall-through comment "falls through" (5.2)' => ["switch (\$x) {\n    case 1:\n        \$x++;\n        /* Falls through to the default. */\n    default:\n        break;\n}"];
        yield 'empty case groups need no comment (5.2)' => ["switch (\$x) {\n    case 1:\n    case 2:\n        break;\n}"];
        yield 'single-line parameter attribute (12.2)' => ["function f(#[\\SensitiveParameter] string \$secret): void {}"];
    }

    #[Test]
    #[DataProvider('nonconformingSources')]
    public function rejectsEachObligationThePresetDoesNotVerify(string $source, string $message): void
    {
        $this->withFixture($source, function (string $file) use ($message): void {
            [$exitCode, $output] = $this->execute([PHP_BINARY, __DIR__ . '/../../tools/php-style-supplement.php', $file]);
            self::assertSame(1, $exitCode, $output);
            self::assertStringContainsString($message, $output);
        });
    }

    /** @return iterable<string, array{string, string}> */
    public static function nonconformingSources(): iterable
    {
        yield 'clone without parentheses (4.7)' => ["\$a = new \\stdClass();\n\$b = clone \$a;", 'clone() SHOULD be called with parentheses'];
        yield 'case body on the case line (5.2)' => ["switch (\$x) {\n    case 1: echo 1;\n        break;\n}", 'A case line MUST contain only'];
        yield 'case body in braces (5.2)' => ["switch (\$x) {\n    case 1: {\n        echo 1;\n        break;\n    }\n}", 'A case body MUST NOT be wrapped in braces'];
        yield 'case body in braces on the next line (5.2)' => ["switch (\$x) {\n    case 1:\n    {\n        echo 1;\n        break;\n    }\n}", 'A case body MUST NOT be wrapped in braces'];
        yield 'multi-line case without parentheses (5.2)' => ["switch (true) {\n    case \$a === 10\n        && \$b === 20:\n        echo 1;\n        break;\n}", 'A multi-line case condition MUST be wrapped in parentheses'];
        yield 'middle case falls through without a comment (5.2)' => ["switch (\$x) {\n    case 1:\n        \$x++;\n    case 2:\n        break;\n}", 'A non-empty case MUST end with a termination statement or include a clear fall-through comment'];
        yield 'unclear comment does not mark a fall-through (5.2)' => ["switch (\$x) {\n    case 1:\n        \$x++;\n        // increment\n    case 2:\n        break;\n}", 'A non-empty case MUST end with a termination statement or include a clear fall-through comment'];
        yield 'alternative syntax final case without termination (5.2)' => ["switch (\$x):\n    case 1:\n        break;\n    default:\n        \$x++;\nendswitch;", 'The final non-empty case MUST end with'];
        yield 'alternative syntax middle case without a comment (5.2)' => ["switch (\$x):\n    case 1:\n        \$x++;\n    default:\n        break;\nendswitch;", 'A non-empty case MUST end with a termination statement or include a clear fall-through comment'];
        yield 'alternative syntax case body on the case line (5.2)' => ["switch (\$x):\n    case 1: \$x++;\n        break;\nendswitch;", 'A case line MUST contain only'];
        yield 'final case without termination (5.2)' => ["switch (\$x) {\n    case 1:\n        echo 1;\n        break;\n    case 2:\n        echo 2;\n}", 'The final non-empty case MUST end with'];
        yield 'empty-body closure (7)' => ["\$noOp = function () {};", 'An empty-body closure SHOULD be replaced with an arrow function'];
        yield 'blank line after new before anonymous-class attributes (8)' => ["\$example = new\n\n    #[\\AllowDynamicProperties]\n    class {};", 'Anonymous-class attributes MUST start on the line after `new`'];
        yield 'blank line before the anonymous class (8, 12.2)' => ["\$example = new\n    #[\\AllowDynamicProperties]\n\n    class {};", 'No blank line may separate attribute blocks or the attributes and the structure'];
        yield 'second anonymous-class block indented differently (8)' => ["\$example = new\n    #[\\AllowDynamicProperties]\n        #[Other]\n    class {};", 'Anonymous-class attributes MUST start on the line after `new`'];
        yield 'blank line between attribute blocks (12.2)' => ["#[\\Attribute]\n\n#[\\AllowDynamicProperties]\nfinal class Demo {}", 'No blank line may separate attribute blocks or the attributes and the structure'];
        yield 'blank line between attributes and a class (12.2)' => ["#[\\AllowDynamicProperties]\n\nfinal class Demo {}", 'No blank line may separate attribute blocks or the attributes and the structure'];
        yield 'blank line between attributes and a method (12.2)' => ["final class Demo\n{\n    #[\\Deprecated]\n\n    public function run(): void {}\n}", 'No blank line may separate attribute blocks or the attributes and the structure'];
        yield 'blank line between a docblock and attributes (12.2)' => ["/**\n * Demo.\n */\n\n#[\\AllowDynamicProperties]\nfinal class Demo {}", 'A docblock MUST be followed by its attributes without a blank line'];
        yield 'two attribute blocks on one line in a multi-line context (12.2)' => ["#[\\Attribute] #[\\AllowDynamicProperties]\nfinal class Demo {}", 'Attribute blocks in a multi-line context MUST each start on their own line'];
        yield 'anonymous-class attribute on the new line (8)' => ["\$example = new #[\\Attribute] class {};", 'Anonymous-class attributes MUST start on the line after `new`'];
        yield 'protected enum constant (9)' => ["enum Example\n{\n    protected const A = 1;\n}", 'Non-public enum methods and constants MUST use private'];
        yield 'array bracket on its own line after return (11)' => ["function f(): array\n{\n    return\n    [\n        1,\n    ];\n}", 'The opening bracket of a multi-line array MUST NOT be placed on its own line'];
    }

    /**
     * @param callable(string): void $assertions
     */
    private function withFixture(string $source, callable $assertions): void
    {
        $base = tempnam(sys_get_temp_dir(), 'eligibility-per31-');
        self::assertIsString($base);
        $file = $base . '.php';
        try {
            self::assertTrue(rename($base, $file));
            self::assertNotFalse(file_put_contents($file, "<?php\n\ndeclare(strict_types=1);\n\n" . $source . "\n"));
            $assertions($file);
        } finally {
            if (is_file($file)) {
                unlink($file);
            } elseif (is_file($base)) {
                unlink($base);
            }
        }
    }

    /**
     * Runs a command with standard error merged into the captured output.
     *
     * @param list<string> $command
     * @return array{int, string}
     */
    private function execute(array $command): array
    {
        exec(implode(' ', array_map('escapeshellarg', $command)) . ' 2>&1', $output, $exitCode);

        return [$exitCode, implode("\n", $output)];
    }
}
