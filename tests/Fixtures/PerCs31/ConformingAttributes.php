<?php

declare(strict_types=1);

namespace Maatify\Eligibility\Tests\Fixtures\PerCs31;

/**
 * Conforming PER Coding Style 3.1 section 12.2 fixture: a docblock, then
 * attribute blocks on their own lines, then the structure, with no blank lines.
 */
#[\Attribute]
#[\AllowDynamicProperties]
final class ConformingAttributes
{
    /**
     * Attributes immediately before a method.
     */
    #[\Deprecated]
    public function deprecated(): void {}
}
