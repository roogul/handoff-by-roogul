<?php

declare(strict_types=1);

namespace roogul\handoff\tests\unit;

use PHPUnit\Framework\TestCase;
use roogul\handoff\domain\CartRules;

final class CartRulesTest extends TestCase
{
    public function testNormaliseDropsJunkDuplicatesAndKeepsOrder(): void
    {
        self::assertSame(
            [4, 2, 9],
            CartRules::normalise([4, '2', 4, 0, -3, 'abc', '9', 1.5, null, 2]),
        );
    }

    public function testNormaliseCapsTheLength(): void
    {
        self::assertSame([1, 2, 3], CartRules::normalise([1, 2, 3, 4, 5], 3));
    }

    public function testAddAppendsNewItems(): void
    {
        self::assertSame(
            ['ids' => [1, 2], 'status' => 'added'],
            CartRules::add([1], 2),
        );
    }

    public function testAddReportsItemsAlreadyPresent(): void
    {
        self::assertSame(
            ['ids' => [1, 2], 'status' => 'present'],
            CartRules::add([1, 2], 2),
        );
    }

    public function testAddRefusesWhenFull(): void
    {
        self::assertSame(
            ['ids' => [1, 2], 'status' => 'full'],
            CartRules::add([1, 2], 3, 2),
        );
    }

    public function testAddRejectsInvalidIds(): void
    {
        self::assertSame(
            ['ids' => [1], 'status' => 'invalid'],
            CartRules::add([1], 0),
        );
    }

    public function testWithoutIdsRemovesOnlyTheGivenIds(): void
    {
        self::assertSame([1, 3], CartRules::withoutIds([1, 2, 3, 4], [2, 4, 99]));
    }

    public function testPartitionSplitsKeptAndDropped(): void
    {
        self::assertSame(
            ['kept' => [1, 3], 'dropped' => [2]],
            CartRules::partition([1, 2, 3], [3, 1]),
        );
    }

    public function testMergeUpsellsDeduplicatesAcrossItems(): void
    {
        // Items 10 and 11 both offer 50. Item 12 offers 11, but 11 is already in the cart.
        self::assertSame(
            [50, 60],
            CartRules::mergeUpsells([[50, 60], [50], [11, 50]], [10, 11, 12]),
        );
    }

    public function testMergeUpsellsNeverOffersAnItemAlreadyInTheCart(): void
    {
        self::assertSame([], CartRules::mergeUpsells([[1, 2]], [1, 2]));
    }

    public function testMergeUpsellsIgnoresEmptyOrInvalidLists(): void
    {
        self::assertSame([], CartRules::mergeUpsells([], [1]));
        self::assertSame([7], CartRules::mergeUpsells([[0, -1, 7]], [1]));
    }

    public function testRememberCheckoutStoresEntriesByStripeSession(): void
    {
        self::assertSame(
            ['cs_1' => [5, 6]],
            CartRules::rememberCheckout([], 'cs_1', [5, 6]),
        );
    }

    public function testRememberCheckoutReplacesAnExistingSessionAndCaps(): void
    {
        $pending = ['cs_1' => [1], 'cs_2' => [2], 'cs_3' => [3]];
        $pending = CartRules::rememberCheckout($pending, 'cs_1', [9], 3);
        self::assertSame(['cs_2' => [2], 'cs_3' => [3], 'cs_1' => [9]], $pending);

        $pending = CartRules::rememberCheckout($pending, 'cs_4', [4], 3);
        self::assertSame(['cs_3' => [3], 'cs_1' => [9], 'cs_4' => [4]], $pending);
    }
}
