<?php

declare(strict_types=1);

namespace roogul\handoff\stripe;

final class SyncResult
{
    public function __construct(
        public readonly string $productId,
        public readonly string $priceId,
        public readonly int $price,
        public readonly string $currency,
        public readonly string $taxBehavior,
        public readonly bool $archivedPrice,
        public readonly ?string $offerPriceId = null,
        public readonly ?int $offerPrice = null,
        public readonly ?string $salePriceId = null,
        public readonly ?int $salePrice = null,
    ) {
    }
}
