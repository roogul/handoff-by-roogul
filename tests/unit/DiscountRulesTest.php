<?php

declare(strict_types=1);

namespace roogul\handoff\tests\unit;

use PHPUnit\Framework\TestCase;
use roogul\handoff\domain\DiscountRules;
use roogul\handoff\stripe\CheckoutLine;
use roogul\handoff\stripe\CheckoutRequest;
use roogul\handoff\stripe\CheckoutSessionBuilder;

final class DiscountRulesTest extends TestCase
{
    public function testPercentageDiscountOnEligibleProductsOnly(): void
    {
        $items = [
            ['entryId' => 1, 'amount' => 2000, 'currency' => 'gbp'],
            ['entryId' => 2, 'amount' => 3000, 'currency' => 'gbp'],
            ['entryId' => 99, 'amount' => 5000, 'currency' => 'gbp'], // not eligible
        ];

        $rule = [
            'id' => 10,
            'name' => '2-Pack 20% Off',
            'enabled' => true,
            'requiredQuantity' => 2,
            'discountType' => DiscountRules::TYPE_PERCENT,
            'percentOff' => 20.0,
            'amountOff' => null,
            'currency' => 'gbp',
            'appliesToAll' => false,
            'eligibleEntryIds' => [1, 2, 3],
            'stripeCouponId' => 'cpn_123',
        ];

        $match = DiscountRules::bestMatch($items, [$rule]);

        self::assertNotNull($match);
        self::assertSame(10, $match->discountId);
        // 20% of (2000 + 3000) = 1000; subtotal = 10000; total = 9000
        self::assertSame(1000, $match->saving);
        self::assertSame(10000, $match->subtotal);
        self::assertSame(9000, $match->total);
        self::assertSame('cpn_123', $match->stripeCouponId);
        // Line 1: 20% of 2000 = 400; Line 2: 20% of 3000 = 600; Line 99: not eligible
        self::assertSame([1 => 400, 2 => 600], $match->lineSavings);
    }

    public function testPercentageDiscountOnEntireCart(): void
    {
        $items = [
            ['entryId' => 1, 'amount' => 2000, 'currency' => 'gbp'],
            ['entryId' => 2, 'amount' => 3000, 'currency' => 'gbp'],
            ['entryId' => 99, 'amount' => 5000, 'currency' => 'gbp'],
        ];

        $rule = [
            'id' => 11,
            'name' => 'Bundle 20% Off Whole Cart',
            'enabled' => true,
            'requiredQuantity' => 2,
            'discountType' => DiscountRules::TYPE_PERCENT,
            'percentOff' => 20.0,
            'amountOff' => null,
            'currency' => 'gbp',
            'appliesToAll' => true,
            'eligibleEntryIds' => [1, 2],
            'stripeCouponId' => 'cpn_all',
        ];

        $match = DiscountRules::bestMatch($items, [$rule]);

        self::assertNotNull($match);
        // 20% of 10000 = 2000
        self::assertSame(2000, $match->saving);
        self::assertSame(8000, $match->total);
    }

    public function testFixedAmountIsCappedAtBaseSubtotal(): void
    {
        $items = [
            ['entryId' => 1, 'amount' => 500, 'currency' => 'gbp'],
            ['entryId' => 2, 'amount' => 500, 'currency' => 'gbp'],
        ];

        $rule = [
            'id' => 12,
            'name' => '£20 Off',
            'enabled' => true,
            'requiredQuantity' => 2,
            'discountType' => DiscountRules::TYPE_FIXED,
            'percentOff' => null,
            'amountOff' => 2000,
            'currency' => 'gbp',
            'appliesToAll' => false,
            'eligibleEntryIds' => [],
            'stripeCouponId' => 'cpn_fixed',
        ];

        $match = DiscountRules::bestMatch($items, [$rule]);

        self::assertNotNull($match);
        self::assertSame(1000, $match->saving);
        self::assertSame(0, $match->total);
    }

    public function testPicksHighestSavingWhenMultipleRulesMatch(): void
    {
        $items = [
            ['entryId' => 1, 'amount' => 4000, 'currency' => 'gbp'],
            ['entryId' => 2, 'amount' => 4000, 'currency' => 'gbp'],
            ['entryId' => 3, 'amount' => 4000, 'currency' => 'gbp'],
        ];

        $rules = [
            [
                'id' => 1,
                'name' => '10% Off 2+',
                'enabled' => true,
                'requiredQuantity' => 2,
                'discountType' => DiscountRules::TYPE_PERCENT,
                'percentOff' => 10.0, // 1200 saving
                'amountOff' => null,
                'currency' => 'gbp',
                'appliesToAll' => true,
                'eligibleEntryIds' => [],
                'stripeCouponId' => 'cpn_10',
            ],
            [
                'id' => 2,
                'name' => '£25 Off 3+',
                'enabled' => true,
                'requiredQuantity' => 3,
                'discountType' => DiscountRules::TYPE_FIXED,
                'percentOff' => null,
                'amountOff' => 2500, // 2500 saving -> winner
                'currency' => 'gbp',
                'appliesToAll' => true,
                'eligibleEntryIds' => [],
                'stripeCouponId' => 'cpn_25',
            ],
        ];

        $match = DiscountRules::bestMatch($items, $rules);

        self::assertNotNull($match);
        self::assertSame(2, $match->discountId);
        self::assertSame(2500, $match->saving);
        self::assertSame('cpn_25', $match->stripeCouponId);
    }

    public function testSkipsDisabledOrUnmetOrWrongCurrencyRules(): void
    {
        $items = [
            ['entryId' => 1, 'amount' => 2000, 'currency' => 'gbp'],
            ['entryId' => 2, 'amount' => 2000, 'currency' => 'gbp'],
        ];

        $rules = [
            [
                'id' => 1,
                'name' => 'Disabled',
                'enabled' => false,
                'requiredQuantity' => 2,
                'discountType' => DiscountRules::TYPE_PERCENT,
                'percentOff' => 50.0,
                'amountOff' => null,
                'currency' => 'gbp',
                'appliesToAll' => true,
                'eligibleEntryIds' => [],
                'stripeCouponId' => 'cpn_dis',
            ],
            [
                'id' => 2,
                'name' => 'Needs 3',
                'enabled' => true,
                'requiredQuantity' => 3,
                'discountType' => DiscountRules::TYPE_PERCENT,
                'percentOff' => 50.0,
                'amountOff' => null,
                'currency' => 'gbp',
                'appliesToAll' => true,
                'eligibleEntryIds' => [],
                'stripeCouponId' => 'cpn_3',
            ],
            [
                'id' => 3,
                'name' => 'USD only',
                'enabled' => true,
                'requiredQuantity' => 2,
                'discountType' => DiscountRules::TYPE_FIXED,
                'percentOff' => null,
                'amountOff' => 500,
                'currency' => 'usd',
                'appliesToAll' => true,
                'eligibleEntryIds' => [],
                'stripeCouponId' => 'cpn_usd',
            ],
        ];

        self::assertNull(DiscountRules::bestMatch($items, $rules));
    }

    public function testCheckoutSessionBuilderAppliesCouponAndOmitsPromoCodes(): void
    {
        $request = new CheckoutRequest(
            lines: [new CheckoutLine('price_1', 1), new CheckoutLine('price_2', 2)],
            entryId: 1,
            siteId: 1,
            consentMessage: 'Agree',
            consentTextVersion: '1',
            successUrl: 'https://example.test/handoff/thanks?session_id={CHECKOUT_SESSION_ID}',
            cancelUrl: 'https://example.test/handoff/cart',
            allowPromotionCodes: true,
            stripeCouponId: 'cpn_bundle',
        );

        $params = (new CheckoutSessionBuilder())->params($request);

        self::assertSame([['coupon' => 'cpn_bundle']], $params['discounts'] ?? null);
        self::assertArrayNotHasKey('allow_promotion_codes', $params);
    }
}
