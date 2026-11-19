<?php

declare(strict_types=1);

namespace roogul\handoff\stripe;

final class CheckoutLine
{
    public function __construct(
        public readonly string $stripePriceId,
        public readonly int $entryId,
    ) {
    }
}
