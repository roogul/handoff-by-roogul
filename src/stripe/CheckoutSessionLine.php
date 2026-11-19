<?php

declare(strict_types=1);

namespace roogul\handoff\stripe;

final class CheckoutSessionLine
{
    public function __construct(
        public readonly ?string $priceId,
        public readonly ?int $amount,
        public readonly ?string $description,
    ) {
    }
}
