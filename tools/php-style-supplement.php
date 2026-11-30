<?php

declare(strict_types=1);

/*
 * Supplemental PER Coding Style 3.1 verifier for maatify/php-eligibility.
 *
 * Usage:
 *   php tools/php-style-supplement.php [<path> ...]
 *
 * `composer check:style` runs this command between the syntax lint and
 * PHP-CS-Fixer, on the same package-owned PHP files. The fixer configuration
 * uses `@PER-CS3x0`, the newest preset the fixer provides. This verifier covers
 * only the PER Coding Style 3.1 obligations that the preset was shown not to
 * verify: clone() parentheses (4.7), switch case structure (5.2), empty-body
 * closures (7), anonymous-class attributes (8), protected members of enums (9),
 * and multi-line array brackets (11). Obligations the preset or the PHP 8.4
 * syntax floor already verify are not repeated here.
 */

namespace Maatify\Eligibility\Tools;

use InvalidArgumentException;

require_once __DIR__ . '/php-source-directories.php';

/**
 * @return list<string> Violations as "<line>: <message>" for one PHP source.
 */
function perCs31SupplementViolations(string $source): array
{
    $tokens = perCs31Tokens($source);
    $pairs = perCs31Pairs($tokens);
    $lines = explode("\n", str_replace("\r\n", "\n", $source));
    $violations = [];
    foreach ($tokens as $index => $token) {
        switch ($token['type']) {
            case T_CLONE:
                $next = perCs31NextCode($tokens, $index);
                if ($next === null || $tokens[$next]['type'] !== '(') {
                    $violations[] = perCs31Violation($token, 'clone() SHOULD be called with parentheses (PER-CS 3.1 section 4.7).');
                }

                break;
            case T_SWITCH:
                $violations = [...$violations, ...perCs31SwitchViolations($tokens, $pairs, $index)];

                break;
            case T_FUNCTION:
                $violation = perCs31EmptyClosureViolation($tokens, $pairs, $index);
                if ($violation !== null) {
                    $violations[] = $violation;
                }

                break;
            case T_NEW:
                $violations = [...$violations, ...perCs31AnonymousClassViolations($tokens, $pairs, $lines, $index)];

                break;
            case T_ENUM:
                $violations = [...$violations, ...perCs31EnumViolations($tokens, $pairs, $index)];

                break;
            case '[':
                $violation = perCs31ArrayBracketViolation($tokens, $pairs, $index);
                if ($violation !== null) {
                    $violations[] = $violation;
                }

                break;
        }
    }

    return $violations;
}

/**
 * Normalizes token_get_all() output with a line number for every token.
 *
 * @return list<array{type: int|string, text: string, line: int}>
 */
function perCs31Tokens(string $source): array
{
    $tokens = [];
    $line = 1;
    foreach (token_get_all($source) as $raw) {
        if (is_array($raw)) {
            [$type, $text, $line] = $raw;
        } else {
            $type = $raw;
            $text = $raw;
        }

        $tokens[] = ['type' => $type, 'text' => $text, 'line' => $line];
        $line += substr_count($text, "\n");
    }

    return $tokens;
}

/**
 * Maps each opening bracket, brace, or attribute start to its closing token.
 *
 * @param list<array{type: int|string, text: string, line: int}> $tokens
 * @return array<int, int>
 */
function perCs31Pairs(array $tokens): array
{
    $pairs = [];
    $stack = [];
    foreach ($tokens as $index => $token) {
        $type = $token['type'];
        if (in_array($type, ['(', '[', '{', T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES, T_ATTRIBUTE], true)) {
            $stack[] = $index;
        } elseif (in_array($type, [')', ']', '}'], true) && $stack !== []) {
            $pairs[array_pop($stack)] = $index;
        }
    }

    return $pairs;
}

/**
 * @param list<array{type: int|string, text: string, line: int}> $tokens
 */
function perCs31IsTrivia(array $tokens, int $index): bool
{
    return in_array($tokens[$index]['type'], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true);
}

/**
 * @param list<array{type: int|string, text: string, line: int}> $tokens
 */
function perCs31NextCode(array $tokens, int $index): ?int
{
    for ($next = $index + 1; isset($tokens[$next]); ++$next) {
        if (!perCs31IsTrivia($tokens, $next)) {
            return $next;
        }
    }

    return null;
}

/**
 * @param list<array{type: int|string, text: string, line: int}> $tokens
 */
function perCs31PreviousCode(array $tokens, int $index): ?int
{
    for ($previous = $index - 1; $previous >= 0; --$previous) {
        if (!perCs31IsTrivia($tokens, $previous)) {
            return $previous;
        }
    }

    return null;
}

/**
 * Reports whether only whitespace separates the token from the start of its line.
 *
 * @param list<array{type: int|string, text: string, line: int}> $tokens
 */
function perCs31StartsLine(array $tokens, int $index): bool
{
    $previous = $index - 1;
    if ($previous < 0) {
        return true;
    }

    $text = $tokens[$previous]['text'];

    return str_contains($text, "\n") && trim(substr($text, (int) strrpos($text, "\n"))) === '';
}

/**
 * @param array{type: int|string, text: string, line: int} $token
 */
function perCs31Violation(array $token, string $message): string
{
    return sprintf('%d: %s', $token['line'], $message);
}

/**
 * Applies the switch rules that the preset does not verify: the case line
 * content, multi-line case conditions, braces around a case body, and the
 * terminating statement of the final non-empty case. Alternative-syntax
 * switches are outside the package style and are not inspected.
 *
 * @param list<array{type: int|string, text: string, line: int}> $tokens
 * @param array<int, int> $pairs
 * @return list<string>
 */
function perCs31SwitchViolations(array $tokens, array $pairs, int $switch): array
{
    $open = perCs31NextCode($tokens, $switch);
    if ($open === null || $tokens[$open]['type'] !== '(' || !isset($pairs[$open])) {
        return [];
    }

    $body = perCs31NextCode($tokens, $pairs[$open]);
    if ($body === null || $tokens[$body]['type'] !== '{' || !isset($pairs[$body])) {
        return [];
    }

    $violations = [];
    $sections = [];
    $end = $pairs[$body];
    for ($index = $body + 1; $index < $end; ++$index) {
        if (isset($pairs[$index])) {
            $index = $pairs[$index];

            continue;
        }

        $type = $tokens[$index]['type'];
        if ($type !== T_CASE && $type !== T_DEFAULT) {
            continue;
        }

        $colon = perCs31CaseColon($tokens, $pairs, $index, $end);
        if ($colon === null) {
            continue;
        }

        $violations = [...$violations, ...perCs31CaseLineViolations($tokens, $pairs, $index, $colon)];
        if ($sections !== []) {
            $sections[array_key_last($sections)]['end'] = $index;
        }

        $sections[] = ['colon' => $colon, 'end' => $end];
        $index = $colon;
    }

    if ($sections !== []) {
        $last = $sections[array_key_last($sections)];
        $statement = perCs31LastStatementStart($tokens, $pairs, $last['colon'], $last['end']);
        if ($statement !== null && !in_array($tokens[$statement]['type'], [T_BREAK, T_CONTINUE, T_RETURN, T_THROW, T_EXIT, T_GOTO], true)) {
            $violations[] = perCs31Violation(
                $tokens[$statement],
                'The final non-empty case MUST end with a break, return, or similar termination statement (PER-CS 3.1 section 5.2).',
            );
        }
    }

    return $violations;
}

/**
 * Finds the colon that ends a case or default label, skipping nested brackets
 * and the colon of each ternary operator in the condition.
 *
 * @param list<array{type: int|string, text: string, line: int}> $tokens
 * @param array<int, int> $pairs
 */
function perCs31CaseColon(array $tokens, array $pairs, int $label, int $end): ?int
{
    $ternaries = 0;
    for ($index = $label + 1; $index < $end; ++$index) {
        if (isset($pairs[$index])) {
            $index = $pairs[$index];

            continue;
        }

        $type = $tokens[$index]['type'];
        if ($type === '?') {
            ++$ternaries;
        } elseif ($type === ':' || $type === ';') {
            if ($type === ':' && $ternaries > 0) {
                --$ternaries;

                continue;
            }

            return $index;
        }
    }

    return null;
}

/**
 * @param list<array{type: int|string, text: string, line: int}> $tokens
 * @param array<int, int> $pairs
 * @return list<string>
 */
function perCs31CaseLineViolations(array $tokens, array $pairs, int $label, int $colon): array
{
    $violations = [];
    for ($index = $colon + 1; isset($tokens[$index]); ++$index) {
        $token = $tokens[$index];
        if ($token['type'] === T_WHITESPACE && str_contains($token['text'], "\n")) {
            break;
        }

        if ($token['type'] === T_COMMENT && (str_starts_with($token['text'], '//') || str_starts_with($token['text'], '#'))) {
            break;
        }

        if (!perCs31IsTrivia($tokens, $index)) {
            $violations[] = perCs31Violation(
                $token,
                $token['type'] === '{'
                    ? 'A case body MUST NOT be wrapped in braces (PER-CS 3.1 section 5.2).'
                    : 'A case line MUST contain only the case keyword, its condition, and a colon (PER-CS 3.1 section 5.2).',
            );

            break;
        }
    }

    $next = perCs31NextCode($tokens, $colon);
    if ($next !== null && $tokens[$next]['type'] === '{' && $tokens[$next]['line'] > $tokens[$colon]['line']) {
        $violations[] = perCs31Violation($tokens[$next], 'A case body MUST NOT be wrapped in braces (PER-CS 3.1 section 5.2).');
    }

    if ($tokens[$label]['type'] === T_CASE && $tokens[$colon]['line'] > $tokens[$label]['line']) {
        $open = perCs31NextCode($tokens, $label);
        $close = $open !== null ? ($pairs[$open] ?? null) : null;
        $valid = $open !== null
            && $tokens[$open]['type'] === '('
            && $tokens[$open]['line'] === $tokens[$label]['line']
            && $close !== null
            && $close + 1 === $colon
            && perCs31StartsLine($tokens, $close);
        if (!$valid) {
            $violations[] = perCs31Violation(
                $tokens[$label],
                'A multi-line case condition MUST be wrapped in parentheses that open on the case line and close on a line containing only "):" (PER-CS 3.1 section 5.2).',
            );
        }
    }

    return $violations;
}

/**
 * Returns the first token of the last top-level statement in a case body, or
 * null for an empty body.
 *
 * @param list<array{type: int|string, text: string, line: int}> $tokens
 * @param array<int, int> $pairs
 */
function perCs31LastStatementStart(array $tokens, array $pairs, int $colon, int $end): ?int
{
    $last = null;
    $expectStart = true;
    for ($index = $colon + 1; $index < $end; ++$index) {
        if (perCs31IsTrivia($tokens, $index)) {
            continue;
        }

        $type = $tokens[$index]['type'];
        if ($expectStart && !in_array($type, [';', T_ELSE, T_ELSEIF, T_CATCH, T_FINALLY], true)) {
            $last = $index;
        }

        $expectStart = false;
        if ($type === ';') {
            $expectStart = true;
        } elseif (isset($pairs[$index])) {
            $closing = $pairs[$index];
            $expectStart = $type === '{';
            $index = $closing;
        }
    }

    return $last;
}

/**
 * Reports an empty-body closure without `use` or a return type, which can be
 * an arrow function.
 *
 * @param list<array{type: int|string, text: string, line: int}> $tokens
 * @param array<int, int> $pairs
 */
function perCs31EmptyClosureViolation(array $tokens, array $pairs, int $function): ?string
{
    $open = perCs31NextCode($tokens, $function);
    if ($open !== null && $tokens[$open]['type'] === '&') {
        $open = perCs31NextCode($tokens, $open);
    }

    if ($open === null || $tokens[$open]['type'] !== '(' || !isset($pairs[$open])) {
        return null;
    }

    $body = perCs31NextCode($tokens, $pairs[$open]);
    if ($body === null || $tokens[$body]['type'] !== '{' || !isset($pairs[$body])) {
        return null;
    }

    if (perCs31NextCode($tokens, $body) !== $pairs[$body]) {
        return null;
    }

    return perCs31Violation($tokens[$function], 'An empty-body closure SHOULD be replaced with an arrow function (PER-CS 3.1 section 7).');
}

/**
 * @param list<array{type: int|string, text: string, line: int}> $tokens
 * @param array<int, int> $pairs
 * @param list<string> $lines
 * @return list<string>
 */
function perCs31AnonymousClassViolations(array $tokens, array $pairs, array $lines, int $new): array
{
    $attribute = perCs31NextCode($tokens, $new);
    if ($attribute === null || $tokens[$attribute]['type'] !== T_ATTRIBUTE || !isset($pairs[$attribute])) {
        return [];
    }

    $lastAttribute = $attribute;
    $class = perCs31NextCode($tokens, $pairs[$attribute]);
    while ($class !== null && $tokens[$class]['type'] === T_ATTRIBUTE && isset($pairs[$class])) {
        $lastAttribute = $class;
        $class = perCs31NextCode($tokens, $pairs[$class]);
    }

    if ($class === null || $tokens[$class]['type'] !== T_CLASS) {
        return [];
    }

    $message = 'Anonymous-class attributes MUST start on the line after `new`, indented once, and the class declaration MUST start on a new line at the same indentation (PER-CS 3.1 section 8).';
    $indent = static fn(int $line): int => strlen($lines[$line - 1] ?? '') - strlen(ltrim($lines[$line - 1] ?? ''));
    $attributeLine = $tokens[$attribute]['line'];
    $classLine = $tokens[$class]['line'];
    $valid = $attributeLine > $tokens[$new]['line']
        && perCs31StartsLine($tokens, $attribute)
        && $classLine > $tokens[$pairs[$lastAttribute]]['line']
        && perCs31StartsLine($tokens, $class)
        && $indent($attributeLine) === $indent($tokens[$new]['line']) + 4
        && $indent($classLine) === $indent($attributeLine);

    return $valid ? [] : [perCs31Violation($tokens[$new], $message)];
}

/**
 * @param list<array{type: int|string, text: string, line: int}> $tokens
 * @param array<int, int> $pairs
 * @return list<string>
 */
function perCs31EnumViolations(array $tokens, array $pairs, int $enum): array
{
    $body = null;
    for ($index = $enum + 1; isset($tokens[$index]); ++$index) {
        if ($tokens[$index]['type'] === '{') {
            $body = $index;

            break;
        }

        if ($tokens[$index]['type'] === ';') {
            return [];
        }
    }

    if ($body === null || !isset($pairs[$body])) {
        return [];
    }

    $violations = [];
    for ($index = $body + 1; $index < $pairs[$body]; ++$index) {
        if (isset($pairs[$index])) {
            $index = $pairs[$index];

            continue;
        }

        if ($tokens[$index]['type'] === T_PROTECTED) {
            $violations[] = perCs31Violation($tokens[$index], 'Non-public enum methods and constants MUST use private instead of protected (PER-CS 3.1 section 9).');
        }
    }

    return $violations;
}

/**
 * Reports the opening bracket of a multi-line short array placed on its own
 * line apart from the construct that owns it, such as an assignment, return,
 * or array key.
 *
 * @param list<array{type: int|string, text: string, line: int}> $tokens
 * @param array<int, int> $pairs
 */
function perCs31ArrayBracketViolation(array $tokens, array $pairs, int $bracket): ?string
{
    if (!isset($pairs[$bracket]) || $tokens[$pairs[$bracket]]['line'] === $tokens[$bracket]['line']) {
        return null;
    }

    if (!perCs31StartsLine($tokens, $bracket)) {
        return null;
    }

    // A bracket after a variable, call, or name is an index access. A bracket
    // that opens an item of a multi-line list, as in the section 11 example of
    // a nested array, begins its own line by the list layout rules.
    $previous = perCs31PreviousCode($tokens, $bracket);
    if ($previous !== null && in_array($tokens[$previous]['type'], [T_VARIABLE, ')', ']', '}', T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NAME_RELATIVE, ',', '(', '['], true)) {
        return null;
    }

    return perCs31Violation($tokens[$bracket], 'The opening bracket of a multi-line array MUST NOT be placed on its own line (PER-CS 3.1 section 11).');
}

/**
 * Checks the given paths, or every package-owned PHP path, and returns the exit code.
 */
function perCs31SupplementCli(mixed $argv): int
{
    $roots = is_array($argv) ? array_values(array_filter(array_slice($argv, 1), 'is_string')) : [];
    try {
        $files = packagePhpSourceFiles($roots === [] ? packagePhpSourceRoots(dirname(__DIR__)) : $roots);
    } catch (InvalidArgumentException $exception) {
        fwrite(STDERR, $exception->getMessage() . PHP_EOL);

        return 1;
    }

    if ($files === []) {
        fwrite(STDERR, "error: no PHP files found for the PER-CS 3.1 supplement.\n");

        return 1;
    }

    $failures = [];
    foreach ($files as $file) {
        $source = file_get_contents($file->getPathname());
        if ($source === false) {
            $failures[] = $file->getPathname() . ': could not read the PHP source.';

            continue;
        }

        foreach (perCs31SupplementViolations($source) as $violation) {
            $failures[] = $file->getPathname() . ':' . $violation;
        }
    }

    if ($failures !== []) {
        fwrite(STDERR, implode(PHP_EOL, $failures) . PHP_EOL);

        return 1;
    }

    printf("PER-CS 3.1 supplement passed: %d file(s) checked.\n", count($files));

    return 0;
}

if (PHP_SAPI === 'cli' && is_string($_SERVER['SCRIPT_FILENAME'] ?? null) && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    exit(perCs31SupplementCli($_SERVER['argv'] ?? null));
}
