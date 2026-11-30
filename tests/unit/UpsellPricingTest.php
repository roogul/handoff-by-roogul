<?php

declare(strict_types=1);

namespace roogul\handoff\tests\unit;

use PHPUnit\Framework\TestCase;
use roogul\handoff\domain\UpsellPricing;

final class UpsellPricingTest extends TestCase
{
    public function testOfferPriceOverridesRegularOrSalePrice(): void
    {
        self::assertSame(499, UpsellPricing::amount(499, 1230));
        self::assertSame('price_offer', UpsellPricing::stripePriceId(499, 'price_offer', 'price_regular'));
    }

    public function testWithoutOfferPriceUsesThePriceInEffect(): void
    {
        self::assertSame(98000, UpsellPricing::amount(null, 98000));
        self::assertSame('price_sale', UpsellPricing::stripePriceId(null, null, 'price_sale'));
        self::assertNull(UpsellPricing::amount(null, null));
    }

    public function testPurchasableProductWithoutOfferPriceIsOfferable(): void
    {
        self::assertTrue(UpsellPricing::isOfferable(true, null, null));
    }

    public function testUnpurchasableProductIsNeverOfferable(): void
    {
        self::assertFalse(UpsellPricing::isOfferable(false, null, null));
        self::assertFalse(UpsellPricing::isOfferable(false, 499, 'price_offer'));
    }

    public function testOfferPriceMustHaveSyncedToStripeFirst(): void
    {
        self::assertFalse(UpsellPricing::isOfferable(true, 499, null));
        self::assertFalse(UpsellPricing::isOfferable(true, 499, ''));
        self::assertTrue(UpsellPricing::isOfferable(true, 499, 'price_offer'));
    }
}
