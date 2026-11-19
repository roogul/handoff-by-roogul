<?php

declare(strict_types=1);

namespace roogul\handoff\domain;

final class RefundDecision
{
    public function __construct(
        public readonly string $status,
        public readonly bool $revokeGrants,
    ) {
    }
}
