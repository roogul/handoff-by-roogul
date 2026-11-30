<?php

declare(strict_types=1);

namespace roogul\handoff\domain;

/**
 * What was known about the buyer's ad consent when checkout started.
 *
 * Tracking identifiers exist only when consent was granted.
 */
final class AdCheckoutContext
{
    public function __construct(
        public readonly bool $consent,
        public readonly ?int $consentAt = null,
        public readonly ?AdTracking $tracking = null,
    ) {
    }

    public static function denied(): self
    {
        return new self(false);
    }
}
