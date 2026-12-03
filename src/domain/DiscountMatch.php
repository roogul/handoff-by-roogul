<?php

declare(strict_types=1);

namespace roogul\handoff\domain;

/**
 * The winning cart discount for a given basket.
 */
final class DiscountMatch
{
    public function __construct(
        public readonly int $discountId,
        public readonly string $name,
        /** Saving in minor units (e.g. 1500 for £15.00). */
        public readonly int $saving,
        /** Basket subtotal before discount, in minor units. */
        public readonly int $subtotal,
        /** Basket total after discount, in minor units. */
        public readonly int $total,
        public readonly string $currency,
        public readonly ?string $stripeCouponId,
        public readonly bool $appliesToAll,
        public readonly int $eligibleCount,
        /** @var array<int, int> Map of entryId => saving in minor units. */
        public readonly array $lineSavings = [],
    ) {
    }
}
