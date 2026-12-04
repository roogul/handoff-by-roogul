<?php

declare(strict_types=1);

namespace roogul\handoff\domain;

/**
 * Recognises database errors that are safe to retry by running the whole transaction again.
 */
final class DbRetry
{
    /** Attempts in total, including the first. */
    public const MAX_ATTEMPTS = 3;

    /**
     * @param array<int, mixed>|null $errorInfo PDO errorInfo: [SQLSTATE, driver code, message]
     */
    public static function isTransient(?array $errorInfo): bool
    {
        if ($errorInfo === null || $errorInfo === []) {
            return false;
        }
        $sqlState = (string)($errorInfo[0] ?? '');
        $code = (int)($errorInfo[1] ?? 0);

        // 40001: serialization failure (MySQL deadlock 1213, PostgreSQL serialization).
        // 40P01: PostgreSQL deadlock. 1205: MySQL lock wait timeout.
        return $sqlState === '40001' || $sqlState === '40P01' || $code === 1213 || $code === 1205;
    }

    /**
     * Whether a unique-constraint violation names this value as the duplicate.
     *
     * MySQL: "Duplicate entry 'VALUE' for key ...". The value is cut to 64 characters, so a
     * 66-character Checkout Session ID never appears in full. PostgreSQL:
     * "Key (column)=(VALUE) already exists." The delimiters stop a short value such as an
     * incrementing reference from matching inside a longer one.
     *
     * @param array<int, mixed>|null $errorInfo PDO errorInfo: [SQLSTATE, driver code, message]
     */
    public static function isDuplicateOf(?array $errorInfo, string $value): bool
    {
        $detail = is_array($errorInfo) ? (string)($errorInfo[2] ?? '') : '';
        if ($detail === '' || $value === '') {
            return false;
        }

        return str_contains($detail, "'" . mb_substr($value, 0, 64) . "'")
            || str_contains($detail, '=(' . $value . ')');
    }

    /** Randomised backoff in microseconds so retried transactions don't collide again. */
    public static function backoffMicros(int $attempt): int
    {
        return random_int(20_000, 120_000) * max(1, $attempt);
    }
}
