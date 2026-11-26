<?php

declare(strict_types=1);

namespace roogul\handoff\crm;

/**
 * Buyer data passed to CRM adapters after fulfilment.
 */
final class BuyerPayload
{
    /**
     * @param list<string> $productTitles
     * @param list<string> $crmGhlTags Per-product GoHighLevel tags, merged from the order lines.
     */
    public function __construct(
        public readonly string $email,
        public readonly string $orderReference,
        public readonly int $amountTotal,
        public readonly string $currency,
        public readonly array $productTitles,
        public readonly bool $marketingOptIn,
        public readonly ?string $stripeCustomerId = null,
        public readonly array $crmGhlTags = [],
    ) {
    }
}
