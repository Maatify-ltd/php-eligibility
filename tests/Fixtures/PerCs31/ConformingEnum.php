<?php

declare(strict_types=1);

namespace Maatify\Eligibility\Tests\Fixtures\PerCs31;

/** Conforming PER Coding Style 3.1 section 9 fixture: a non-public enum constant is private. */
enum ConformingEnum
{
    private const LIMIT = 1;

    case First;

    public function limit(): int
    {
        return self::LIMIT;
    }
}
