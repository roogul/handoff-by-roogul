<?php

declare(strict_types=1);

namespace roogul\handoff\stripe;

final class ProductSnapshot
{
    public function __construct(
        public readonly int $entryId,
        public readonly int $siteId,
        public readonly string $name,
        public readonly ?string $description,
        public readonly ?string $imageUrl,
        public readonly int $price,
        public readonly string $currency,
        public readonly string $taxCode,
        public readonly string $taxBehavior,
        public readonly ?string $stripeProductId,
        public readonly ?string $stripePriceId,
        public readonly ?int $syncedPrice,
        public readonly ?string $syncedCurrency,
        public readonly ?string $syncedTaxBehavior,
        public readonly ?int $offerPrice = null,
        public readonly ?string $stripeOfferPriceId = null,
        public readonly ?int $syncedOfferPrice = null,
        public readonly ?int $salePrice = null,
        public readonly ?string $stripeSalePriceId = null,
        public readonly ?int $syncedSalePrice = null,
    ) {
    }

    public function withoutImage(): self
    {
        return new self(
            $this->entryId,
            $this->siteId,
            $this->name,
            $this->description,
            null,
            $this->price,
            $this->currency,
            $this->taxCode,
            $this->taxBehavior,
            $this->stripeProductId,
            $this->stripePriceId,
            $this->syncedPrice,
            $this->syncedCurrency,
            $this->syncedTaxBehavior,
            $this->offerPrice,
            $this->stripeOfferPriceId,
            $this->syncedOfferPrice,
            $this->salePrice,
            $this->stripeSalePriceId,
            $this->syncedSalePrice,
        );
    }
}
