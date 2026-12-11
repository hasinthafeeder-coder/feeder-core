<?php

namespace Feeder\Core\Support\Integration;

use Illuminate\Database\QueryException;

/**
 * Portable detection of unique-constraint violations across supported drivers.
 *
 * MySQL / MariaDB: SQLSTATE 23000 + driver code 1062 (ER_DUP_ENTRY)
 * PostgreSQL:      SQLSTATE 23505 (unique_violation)
 * SQLite:          driver code 19 (constraint failed), often with UNIQUE in message
 */
final class IntegrationDatabaseErrors
{
    public static function isUniqueViolation(QueryException $exception): bool
    {
        $sqlState = (string) ($exception->errorInfo[0] ?? '');
        $driverCode = (int) ($exception->errorInfo[1] ?? 0);
        $message = strtolower($exception->getMessage());

        if ($sqlState === '23505') {
            return true;
        }

        if ($driverCode === 1062) {
            return true;
        }

        if ($driverCode === 19 && (str_contains($message, 'unique') || str_contains($message, 'duplicate'))) {
            return true;
        }

        // Some PDO builds surface MySQL duplicates as 23000 without a reliable
        // driver code in errorInfo[1]; require a duplicate/unique message hint.
        if ($sqlState === '23000' && (str_contains($message, 'duplicate') || str_contains($message, 'unique'))) {
            return true;
        }

        return false;
    }
}
