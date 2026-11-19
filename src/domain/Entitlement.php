<?php

declare(strict_types=1);

namespace roogul\handoff\domain;

final class Entitlement
{
    public function __construct(
        public readonly bool $revoked,
        public readonly ?\DateTimeImmutable $expiresAt,
        public readonly int $downloadCount,
        public readonly int $downloadLimit,
        public readonly string $orderStatus,
    ) {
    }
}
