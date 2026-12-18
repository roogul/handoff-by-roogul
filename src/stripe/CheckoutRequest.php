<?php

declare(strict_types=1);

namespace roogul\handoff\stripe;

final class CheckoutRequest
{
    /**
     * @param list<CheckoutLine> $lines
     */
    public function __construct(
        public readonly array $lines,
        public readonly int $entryId,
        public readonly int $siteId,
        public readonly string $consentMessage,
        public readonly string $consentTextVersion,
        public readonly string $successUrl,
        public readonly string $cancelUrl,
        public readonly bool $allowPromotionCodes,
        public readonly bool $marketingOptIn = false,
        /** The buyer's consent cookie granted the marketing category when checkout started. */
        public readonly bool $adConsent = false,
        /** Unix seconds from the consent cookie. */
        public readonly ?int $adConsentAt = null,
        /** Synced Stripe Coupon ID for a matched cart bundle discount. */
        public readonly ?string $stripeCouponId = null,
        /** Prefills Stripe Checkout when set (cart email). */
        public readonly ?string $customerEmail = null,
        /** Unix seconds; null leaves Stripe’s default session lifetime. */
        public readonly ?int $expiresAt = null,
    ) {
    }

    /**
     * @param list<CheckoutLine> $lines
     */
    public static function fromLegacyPrice(
        string $stripePriceId,
        int $entryId,
        int $siteId,
        string $consentMessage,
        string $consentTextVersion,
        string $successUrl,
        string $cancelUrl,
        bool $allowPromotionCodes,
        array $lines = [],
        bool $marketingOptIn = false,
    ): self {
        $resolved = $lines !== [] ? $lines : [new CheckoutLine($stripePriceId, $entryId)];

        return new self(
            $resolved,
            $entryId,
            $siteId,
            $consentMessage,
            $consentTextVersion,
            $successUrl,
            $cancelUrl,
            $allowPromotionCodes,
            $marketingOptIn,
        );
    }
}
