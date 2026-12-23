<?php

declare(strict_types=1);

namespace Maatify\Eligibility\Management\Repository\Pdo;

/**
 * @internal MySQL/MariaDB driver-specific evidence used by the PDO repository.
 */
final class MySqlConcurrencyConflictClassifier
{
    private const LOCK_WAIT_TIMEOUT = 1205;

    private const DEADLOCK = 1213;

    private function __construct() {}

    /** Identifies only the MySQL lock-wait-timeout/deadlock driver codes used for concurrency translation. */
    public static function isConcurrencyConflict(\PDOException $exception): bool
    {
        $errorInfo = $exception->errorInfo;
        $driverCode = is_array($errorInfo) ? ($errorInfo[1] ?? null) : null;

        return self::isConcurrencyDriverCode($driverCode);
    }

    /** Accepts the exact driver codes as an int or as PDO's numeric text, and nothing else. */
    public static function isConcurrencyDriverCode(mixed $driverCode): bool
    {
        return in_array($driverCode, [
            self::LOCK_WAIT_TIMEOUT,
            self::DEADLOCK,
            (string) self::LOCK_WAIT_TIMEOUT,
            (string) self::DEADLOCK,
        ], true);
    }
}
