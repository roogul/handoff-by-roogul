<?php

declare(strict_types=1);

namespace roogul\handoff\ads;

/**
 * Outcome of one send attempt. The status is what the audit log records.
 */
final class AdSendResult
{
    public const SENT = 'sent';
    /** Transient problem: try again later. */
    public const RETRY = 'retry';
    /** Permanent problem: retrying would not help. */
    public const FAILED = 'failed';
    /** Deliberately not sent, for example consent was not given. */
    public const SKIPPED = 'skipped';

    private function __construct(
        public readonly string $status,
        public readonly ?int $httpStatus,
        public readonly ?string $detail,
    ) {
    }

    public static function sent(?int $httpStatus = null, ?string $detail = null): self
    {
        return new self(self::SENT, $httpStatus, $detail);
    }

    public static function retry(?int $httpStatus, string $detail): self
    {
        return new self(self::RETRY, $httpStatus, $detail);
    }

    public static function failed(?int $httpStatus, string $detail): self
    {
        return new self(self::FAILED, $httpStatus, $detail);
    }

    public static function skipped(string $reason): self
    {
        return new self(self::SKIPPED, null, $reason);
    }

    public function isRetry(): bool
    {
        return $this->status === self::RETRY;
    }

    /** Same result, turned into a permanent failure once retries are used up. */
    public function givingUp(int $attempts): self
    {
        return new self(self::FAILED, $this->httpStatus, 'Gave up after ' . $attempts . ' attempts. ' . (string)$this->detail);
    }
}
