<?php

declare(strict_types=1);

namespace roogul\handoff\domain;

/**
 * Digital content can be supplied immediately only after the buyer accepts the waiver.
 */
final class ConsentDecision
{
    public function __construct(
        public readonly bool $fulfil,
        public readonly bool $needsReview,
        public readonly ?string $reason,
    ) {
    }

    public static function fromStripeConsent(?string $consent): self
    {
        if ($consent === 'accepted') {
            return new self(true, false, null);
        }

        return new self(false, true, 'consent_missing');
    }
}
