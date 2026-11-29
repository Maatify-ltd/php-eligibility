<?php

declare(strict_types=1);

use function Maatify\Eligibility\Tools\qualifiesPhpFloor;

require_once __DIR__ . '/php-floor-policy.php';

printf("Running PHP %s\n", PHP_VERSION);

if (!qualifiesPhpFloor(PHP_VERSION)) {
    fwrite(STDERR, "CI requires a Stable PHP 8.4.27+ or 8.5.12+ patch within the corresponding minor.\n");
    exit(1);
}
