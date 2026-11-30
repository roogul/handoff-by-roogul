<?php

declare(strict_types=1);

namespace roogul\handoff\domain;

/**
 * A paid order, as the ad platforms need to see it. Built only for buyers who consented.
 */
final class AdPurchase
{
    /**
     * @param list<array{id: ?string, name: string, amount: int}> $items Amounts in minor units.
     */
    public function __construct(
        /** Shared with the browser event for de-duplication: Meta `event_id`, GA4 `transaction_id`. */
        public readonly string $reference,
        public readonly string $email,
        public readonly int $amountTotal,
        public readonly int $amountTax,
        public readonly string $currency,
        /** Unix seconds when the order was placed. */
        public readonly int $occurredAt,
        public readonly array $items,
        public readonly AdTracking $tracking,
        public readonly string $sourceUrl,
    ) {
    }
}
