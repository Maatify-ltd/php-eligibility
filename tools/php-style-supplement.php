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
 * verify: clone() parentheses (4.7), switch case structure and termination
 * (5.2, replacing the fixer's `no_break_comment`), empty-body closures (7),
 * anonymous-class and structure attribute placement (8 and 12.2), protected
 * members of enums (9), and multi-line array brackets (11). Obligations the
 * preset or the PHP 8.4 syntax floor already verify are not repeated here.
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
    $enclosing = perCs31EnclosingOpeners($tokens);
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
            case T_ATTRIBUTE:
                $violations = [...$violations, ...perCs31AttributePlacementViolations($tokens, $pairs, $enclosing, $lines, $index)];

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
 * Maps each token to the type of its innermost enclosing bracket, brace, or
 * attribute block, or null at the top level.
 *
 * @param list<array{type: int|string, text: string, line: int}> $tokens
 * @return array<int, int|string|null>
 */
function perCs31EnclosingOpeners(array $tokens): array
{
    $enclosing = [];
    $stack = [];
    foreach ($tokens as $index => $token) {
        $type = $token['type'];
        if (in_array($type, [')', ']', '}'], true) && $stack !== []) {
            array_pop($stack);
        }

        $enclosing[$index] = $stack === [] ? null : $stack[array_key_last($stack)];
        if (in_array($type, ['(', '[', '{', T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES, T_ATTRIBUTE], true)) {
            $stack[] = $type;
        }
    }

    return $enclosing;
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
 * Applies the section 5.2 switch rules that the preset does not verify, for
 * brace and alternative (`endswitch`) syntax: the case line content,
 * multi-line case conditions, braces around a case body, and case
 * termination. Every non-empty case MUST end with a break, return, or similar
 * termination statement; a non-final case MAY fall through instead when its
 * body contains a clear comment (see perCs31IsFallThroughComment()). The
 * fixer's `no_break_comment` rule is disabled because it accepts only the
 * text "no break" and rejects other clear comments the standard allows.
 *
 * @param list<array{type: int|string, text: string, line: int}> $tokens
 * @param array<int, int> $pairs
 * @return list<string>
 */
function perCs31SwitchViolations(array $tokens, array $pairs, int $switch): array
{
    $body = perCs31SwitchBody($tokens, $pairs, $switch);
    if ($body === null) {
        return [];
    }

    [$start, $end] = $body;
    $violations = [];
    $sections = [];
    for ($index = $start + 1; $index < $end; ++$index) {
        if ($tokens[$index]['type'] === T_SWITCH) {
            $nested = perCs31SwitchBody($tokens, $pairs, $index);
            if ($nested !== null) {
                $index = $nested[1];
            }

            continue;
        }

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

    $lastSection = array_key_last($sections);
    foreach ($sections as $position => $section) {
        $statement = perCs31LastStatementStart($tokens, $pairs, $section['colon'], $section['end']);
        if ($statement === null || in_array($tokens[$statement]['type'], [T_BREAK, T_CONTINUE, T_RETURN, T_THROW, T_EXIT, T_GOTO], true)) {
            continue;
        }

        if ($position === $lastSection) {
            $violations[] = perCs31Violation(
                $tokens[$statement],
                'The final non-empty case MUST end with a break, return, or similar termination statement (PER-CS 3.1 section 5.2).',
            );
        } elseif (!perCs31SectionHasFallThroughComment($tokens, $section['colon'], $section['end'])) {
            $violations[] = perCs31Violation(
                $tokens[$statement],
                'A non-empty case MUST end with a termination statement or include a clear fall-through comment such as "No break" or "Deliberate fall-through" (PER-CS 3.1 section 5.2).',
            );
        }
    }

    return $violations;
}

/**
 * Returns the token range that delimits a switch body: its braces, or the
 * colon and the matching `endswitch` of the alternative syntax.
 *
 * @param list<array{type: int|string, text: string, line: int}> $tokens
 * @param array<int, int> $pairs
 * @return array{int, int}|null
 */
function perCs31SwitchBody(array $tokens, array $pairs, int $switch): ?array
{
    $open = perCs31NextCode($tokens, $switch);
    if ($open === null || $tokens[$open]['type'] !== '(' || !isset($pairs[$open])) {
        return null;
    }

    $body = perCs31NextCode($tokens, $pairs[$open]);
    if ($body === null) {
        return null;
    }

    if ($tokens[$body]['type'] === '{') {
        return isset($pairs[$body]) ? [$body, $pairs[$body]] : null;
    }

    if ($tokens[$body]['type'] !== ':') {
        return null;
    }

    for ($index = $body + 1; isset($tokens[$index]); ++$index) {
        if ($tokens[$index]['type'] === T_SWITCH) {
            $nested = perCs31SwitchBody($tokens, $pairs, $index);
            if ($nested !== null) {
                $index = $nested[1];
            }
        } elseif (isset($pairs[$index])) {
            $index = $pairs[$index];
        } elseif ($tokens[$index]['type'] === T_ENDSWITCH) {
            return [$body, $index];
        }
    }

    return null;
}

/**
 * Reports whether a case body contains a clear fall-through comment.
 *
 * Accepted wording is deterministic: "no break" (with a space, hyphen, or
 * nothing between the words) or "fall through" / "fall-through" /
 * "fallthrough", including "falls" and "falling", in any letter case. This
 * covers the examples section 5.2 gives ("No break", "Deliberate
 * fall-through") and the fixer's former "no break" text.
 *
 * @param list<array{type: int|string, text: string, line: int}> $tokens
 */
function perCs31SectionHasFallThroughComment(array $tokens, int $colon, int $end): bool
{
    for ($index = $colon + 1; $index < $end; ++$index) {
        if (in_array($tokens[$index]['type'], [T_COMMENT, T_DOC_COMMENT], true) && perCs31IsFallThroughComment($tokens[$index]['text'])) {
            return true;
        }
    }

    return false;
}

function perCs31IsFallThroughComment(string $comment): bool
{
    return preg_match('/\bno[\s-]?break\b|\bfall(?:s|ing)?[\s-]?through\b/i', $comment) === 1;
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
 * Applies attribute placement for a run of attribute blocks that starts at
 * $attribute and describes the next structure, when the run spans more than
 * one line (sections 8 and 12.2): each block starts its own line; no blank
 * line separates a docblock, the blocks, and the structure; and on an
 * anonymous class the first block starts on the line after `new`, indented
 * once, with the class declaration at the same indentation, even when the
 * source is on one line. Attributes inside a parameter or argument list are
 * left to the preset, which verifies them, and any other run on a single line
 * is outside this multi-line rule.
 *
 * @param list<array{type: int|string, text: string, line: int}> $tokens
 * @param array<int, int> $pairs
 * @param array<int, int|string|null> $enclosing
 * @param list<string> $lines
 * @return list<string>
 */
function perCs31AttributePlacementViolations(array $tokens, array $pairs, array $enclosing, array $lines, int $attribute): array
{
    $previous = perCs31PreviousCode($tokens, $attribute);
    if ($previous !== null && $tokens[$previous]['type'] === ']' && in_array($previous, $pairs, true)) {
        $opener = array_search($previous, $pairs, true);
        if ($opener !== false && $tokens[$opener]['type'] === T_ATTRIBUTE) {
            return [];
        }
    }

    if (!isset($pairs[$attribute]) || $enclosing[$attribute] === '(') {
        return [];
    }

    $blocks = [[$attribute, $pairs[$attribute]]];
    $structure = perCs31NextCode($tokens, $pairs[$attribute]);
    while ($structure !== null && $tokens[$structure]['type'] === T_ATTRIBUTE && isset($pairs[$structure])) {
        $blocks[] = [$structure, $pairs[$structure]];
        $structure = perCs31NextCode($tokens, $pairs[$structure]);
    }

    if ($structure === null) {
        return [];
    }

    $anonymousClass = $previous !== null && $tokens[$previous]['type'] === T_NEW && $tokens[$structure]['type'] === T_CLASS;
    if (!$anonymousClass && $tokens[$structure]['line'] === $tokens[$attribute]['line']) {
        return [];
    }

    $violations = [];
    $blank = static function (int $from, int $to) use ($lines): bool {
        for ($line = $from + 1; $line < $to; ++$line) {
            if (trim($lines[$line - 1] ?? '') === '') {
                return true;
            }
        }

        return false;
    };
    $indent = static fn(int $line): int => strlen($lines[$line - 1] ?? '') - strlen(ltrim($lines[$line - 1] ?? ''));

    $docblock = $attribute - 1;
    while ($docblock >= 0 && $tokens[$docblock]['type'] === T_WHITESPACE) {
        --$docblock;
    }

    if ($docblock >= 0 && $tokens[$docblock]['type'] === T_DOC_COMMENT) {
        $docblockEnd = $tokens[$docblock]['line'] + substr_count($tokens[$docblock]['text'], "\n");
        if ($blank($docblockEnd, $tokens[$attribute]['line'])) {
            $violations[] = perCs31Violation($tokens[$attribute], 'A docblock MUST be followed by its attributes without a blank line (PER-CS 3.1 section 12.2).');
        }
    }

    foreach ($blocks as $position => [$start, $close]) {
        if (!perCs31StartsLine($tokens, $start)) {
            $violations[] = perCs31Violation($tokens[$start], 'Attribute blocks in a multi-line context MUST each start on their own line (PER-CS 3.1 section 12.2).');
        }

        $next = $blocks[$position + 1][0] ?? $structure;
        if ($blank($tokens[$close]['line'], $tokens[$next]['line'])) {
            $violations[] = perCs31Violation($tokens[$next], 'No blank line may separate attribute blocks or the attributes and the structure they describe (PER-CS 3.1 section 12.2).');
        }
    }

    if ($anonymousClass) {
        $newLine = $tokens[$previous]['line'];
        $blockIndent = $indent($newLine) + 4;
        $valid = $tokens[$attribute]['line'] === $newLine + 1
            && perCs31StartsLine($tokens, $structure)
            && $indent($tokens[$structure]['line']) === $blockIndent;
        foreach ($blocks as [$start]) {
            $valid = $valid && $indent($tokens[$start]['line']) === $blockIndent;
        }

        if (!$valid) {
            $violations[] = perCs31Violation(
                $tokens[$previous],
                'Anonymous-class attributes MUST start on the line after `new`, indented once, and the class declaration MUST start on a new line at the same indentation (PER-CS 3.1 section 8).',
            );
        }
    }

    return $violations;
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
