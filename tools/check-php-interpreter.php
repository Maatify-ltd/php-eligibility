<?php

declare(strict_types=1);

/*
 * Records the actual PHP interpreter of a verification job and fails when it
 * is not a Stable release. The supported range is the Composer constraint,
 * which `composer check-platform-reqs` checks. Keeping PHP patched is the
 * responsibility of the project that runs it.
 */

use function Maatify\Eligibility\Tools\isStablePhpVersion;

require_once __DIR__ . '/php-interpreter-policy.php';

if (!isStablePhpVersion(PHP_VERSION)) {
    fwrite(STDERR, sprintf("Verification requires a Stable PHP release, not %s.\n", PHP_VERSION));
    exit(1);
}

printf("PHP_INTERPRETER=%s STABLE=PASS\n", PHP_VERSION);
