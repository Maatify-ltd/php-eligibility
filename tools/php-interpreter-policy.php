<?php

declare(strict_types=1);

namespace Maatify\Eligibility\Tools;

/** Accepts an exact Stable PHP patch version and rejects prereleases and incomplete versions. */
function isStablePhpVersion(string $version): bool
{
    return preg_match('/\A[0-9]+\.[0-9]+\.[0-9]+\z/', $version) === 1;
}
