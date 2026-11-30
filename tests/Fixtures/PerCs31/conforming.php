<?php

declare(strict_types=1);

/*
 * Conforming fixture for the PER Coding Style 3.1 obligations that
 * tools/php-style-supplement.php verifies. The file is inside the style scope,
 * so `composer check:style` runs the syntax lint, the supplement, and
 * PHP-CS-Fixer with the repository configuration on it, which shows that the
 * supplement and the `@PER-CS3x0` preset accept the same source.
 * PhpStyleSupplementTest also runs the supplement on it directly.
 */

namespace Maatify\Eligibility\Tests\Fixtures\PerCs31;

enum ConformingEnum
{
    private const LIMIT = 1;

    case First;

    public function limit(): int
    {
        return self::LIMIT;
    }
}

function conformingClone(object $value): object
{
    return clone($value);
}

function conformingSwitch(int $value): int
{
    switch ($value) {
        case 1:
            return 10;
        case (
            $value > 10
            && $value < 20
        ):
            $value++;
            break;
        default:
            $value--;
            break;
    }

    return $value;
}

function conformingArrowFunction(): callable
{
    return fn() => null;
}

function conformingAnonymousClass(): object
{
    return new
        #[\AllowDynamicProperties]
        class {};
}

/**
 * @return list<int|list<int>>
 */
function conformingArrays(): array
{
    return [
        1,
        [
            2,
        ],
    ];
}
