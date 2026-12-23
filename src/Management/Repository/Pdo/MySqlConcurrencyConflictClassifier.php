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

    /** Client and server codes for a connection that no longer exists. */
    private const CONNECTION_LOST = [2006, 2013, 2055, 4031];

    /** SQLSTATE class for connection exceptions. */
    private const CONNECTION_EXCEPTION_CLASS = '08';

    private function __construct() {}

    /** Identifies only the MySQL lock-wait-timeout/deadlock driver codes used for concurrency translation. */
    public static function isConcurrencyConflict(\PDOException $exception): bool
    {
        return self::isConcurrencyDriverCode(self::driverCode($exception));
    }

    /** Identifies a deadlock, after which the database has rolled back the whole transaction. */
    public static function isDeadlock(mixed $driverCode): bool
    {
        return in_array($driverCode, [self::DEADLOCK, (string) self::DEADLOCK], true);
    }

    /** Identifies a lost connection by its documented driver code or by SQLSTATE class 08. */
    public static function isConnectionLost(\PDOException $exception): bool
    {
        $errorInfo = $exception->errorInfo;
        $sqlState = is_array($errorInfo) ? ($errorInfo[0] ?? null) : null;
        if (is_string($sqlState) && str_starts_with($sqlState, self::CONNECTION_EXCEPTION_CLASS)) {
            return true;
        }

        $driverCode = self::driverCode($exception);

        return (is_int($driverCode) || is_string($driverCode))
            && in_array((string) $driverCode, array_map(strval(...), self::CONNECTION_LOST), true);
    }

    /** Returns the driver code that PDO reported, or null when it reported none. */
    public static function driverCode(\PDOException $exception): mixed
    {
        $errorInfo = $exception->errorInfo;

        return is_array($errorInfo) ? ($errorInfo[1] ?? null) : null;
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
