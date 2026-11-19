<?php

declare(strict_types=1);

namespace roogul\handoff\tests\unit;

use PHPUnit\Framework\TestCase;
use roogul\handoff\domain\OfferSelection;

final class OfferSelectionTest extends TestCase
{
    public function testAcceptsOnlyAllowlistedUniqueIds(): void
    {
        self::assertSame(
            [2, 5],
            OfferSelection::accepted([1, 2, 5], [2, 9, 5, 2, 0, -1]),
        );
    }

    public function testEmptySelectionWhenNothingAllowed(): void
    {
        self::assertSame([], OfferSelection::accepted([], [1, 2]));
        self::assertSame([], OfferSelection::accepted([1], []));
    }
}
