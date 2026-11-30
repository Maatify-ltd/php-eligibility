<?php

declare(strict_types=1);

namespace Maatify\Eligibility\Tools;

/** Checks the package's qualifying PHP patch without emulating an interpreter. */
function qualifiesPhpFloor(string $version): bool
{
    $minimumByMinor = [
        '8.4' => '8.4.27',
        '8.5' => '8.5.12',
    ];
    if (preg_match('/\A([0-9]+\.[0-9]+)\.[0-9]+\z/', $version, $parts) !== 1) {
        return false;
    }

    $minimum = $minimumByMinor[$parts[1]] ?? null;

    return $minimum !== null && version_compare($version, $minimum, '>=');
}
