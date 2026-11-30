<?php

declare(strict_types=1);

namespace roogul\handoff\tests\unit;

use PHPUnit\Framework\TestCase;
use roogul\handoff\domain\StorefrontRoutes;

final class StorefrontRoutesTest extends TestCase
{
    public function testNormaliseTrimsSlashesAndLowercases(): void
    {
        self::assertSame('shop', StorefrontRoutes::normalise('  /Shop/ '));
        self::assertSame('ecom-store', StorefrontRoutes::normalise('ecom-store'));
    }

    public function testAcceptsOneSimpleSegment(): void
    {
        foreach (['handoff', 'shop', 'ecom', 'store-2', '2026'] as $prefix) {
            self::assertNull(StorefrontRoutes::problem($prefix), $prefix);
        }
    }

    public function testRejectsBlank(): void
    {
        self::assertSame('required', StorefrontRoutes::problem(''));
        self::assertSame('required', StorefrontRoutes::problem(' / '));
    }

    public function testRejectsMultipleSegmentsAndBadCharacters(): void
    {
        foreach (['shop/ecom', 'my shop', 'shop?', 'index.php', 'shop.php', '-shop', 'sh_op'] as $prefix) {
            self::assertSame('format', StorefrontRoutes::problem($prefix), $prefix);
        }
    }

    public function testRejectsReservedSegments(): void
    {
        foreach (['admin', 'actions', 'cpresources', 'assets', 'web'] as $prefix) {
            self::assertSame('reserved', StorefrontRoutes::problem($prefix), $prefix);
        }
    }

    public function testRejectsOverlongPrefix(): void
    {
        self::assertNull(StorefrontRoutes::problem(str_repeat('a', StorefrontRoutes::MAX_LENGTH)));
        self::assertSame('too_long', StorefrontRoutes::problem(str_repeat('a', StorefrontRoutes::MAX_LENGTH + 1)));
    }

    public function testDetectsSectionCollisions(): void
    {
        $sections = ['blog/{slug}', 'shop/{slug}', null, ''];

        self::assertTrue(StorefrontRoutes::collidesWithUriFormats('shop', $sections));
        self::assertTrue(StorefrontRoutes::collidesWithUriFormats('SHOP', $sections));
        self::assertFalse(StorefrontRoutes::collidesWithUriFormats('ecom', $sections));
        // A section called "shop-news" is not the same segment as "shop".
        self::assertFalse(StorefrontRoutes::collidesWithUriFormats('shop', ['shop-news/{slug}']));
    }

    public function testMessagesNameTheProblem(): void
    {
        self::assertStringContainsString('admin', StorefrontRoutes::message('reserved', 'admin'));
        self::assertNotSame('', StorefrontRoutes::message('unknown', 'x'));
    }
}
