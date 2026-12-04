<?php

declare(strict_types=1);

namespace roogul\handoff\stripe;

use RuntimeException;
use Throwable;

/**
 * A sync failed part-way, after Stripe had already created or changed something (the Product,
 * the default Price, or an offer or sale Price).
 *
 * Carries the Stripe state as it now stands, per Price role, so it's stored with the error: the
 * next sync updates the existing Product instead of creating a duplicate, doesn't create yet
 * another default Price, and recreates any offer or sale Price that is missing or was made with
 * the old currency or tax behaviour (stored with a null amount).
 */
final class PartialSyncException extends RuntimeException
{
    public function __construct(
        public readonly string $productId,
        public readonly string $priceId,
        public readonly int $price,
        public readonly string $currency,
        public readonly string $taxBehavior,
        public readonly ?string $offerPriceId,
        public readonly ?int $offerPrice,
        public readonly ?string $salePriceId,
        public readonly ?int $salePrice,
        Throwable $previous,
    ) {
        parent::__construct($previous->getMessage(), (int)$previous->getCode(), $previous);
    }
}
