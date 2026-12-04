<?php

declare(strict_types=1);

namespace roogul\handoff\models;

/**
 * Stripe ids and sync status for one entry. The sync table is authoritative.
 */
final class SyncState
{
    public function __construct(
        public readonly ?string $stripeProductId,
        public readonly ?string $stripePriceId,
        public readonly ?int $syncedPrice,
        public readonly ?string $syncedCurrency,
        public readonly ?string $syncedTaxBehavior,
        public readonly string $status,
        public readonly ?string $error,
        public readonly ?string $stripeOfferPriceId = null,
        public readonly ?int $syncedOfferPrice = null,
        public readonly ?string $stripeSalePriceId = null,
        public readonly ?int $syncedSalePrice = null,
    ) {
    }

    /** The same Stripe state, marked as an error. */
    public function withError(string $error): self
    {
        return new self(
            $this->stripeProductId,
            $this->stripePriceId,
            $this->syncedPrice,
            $this->syncedCurrency,
            $this->syncedTaxBehavior,
            'error',
            mb_substr($error, 0, 1000),
            $this->stripeOfferPriceId,
            $this->syncedOfferPrice,
            $this->stripeSalePriceId,
            $this->syncedSalePrice,
        );
    }
}
