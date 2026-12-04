<?php

declare(strict_types=1);

namespace roogul\handoff\tests\unit;

use PHPUnit\Framework\TestCase;
use roogul\handoff\domain\WatermarkText;

final class WatermarkTextTest extends TestCase
{
    public function testResolveUsesGlobalWhenInherited(): void
    {
        self::assertNull(WatermarkText::resolve(false, 'Order {orderReference}', WatermarkText::MODE_INHERIT, null));
        self::assertSame(
            'Order {orderReference}',
            WatermarkText::resolve(true, 'Order {orderReference}', WatermarkText::MODE_INHERIT, null),
        );
    }

    public function testResolveHonoursPerProductModeAndTextOverride(): void
    {
        // Global off, product on with custom text
        self::assertSame(
            'VIP copy {orderReference}',
            WatermarkText::resolve(false, 'Global {orderReference}', WatermarkText::MODE_ON, 'VIP copy {orderReference}'),
        );

        // Global on, product off
        self::assertNull(
            WatermarkText::resolve(true, 'Global {orderReference}', WatermarkText::MODE_OFF, 'Ignored'),
        );

        // Global on, product inherit with custom text override
        self::assertSame(
            'Custom {orderReference}',
            WatermarkText::resolve(true, 'Global {orderReference}', WatermarkText::MODE_INHERIT, 'Custom {orderReference}'),
        );
    }

    public function testRenderReplacesOrderReference(): void
    {
        self::assertSame(
            'Licensed to order RGL-7K3F9Q',
            WatermarkText::render('Licensed to order {orderReference}', 'RGL-7K3F9Q'),
        );
    }

    public function testValidateRejectsEmptyOverlongAndUnknownPlaceholders(): void
    {
        self::assertNull(WatermarkText::validate('Licensed to order {orderReference}'));
        self::assertNull(WatermarkText::validate('Confidential copy'));
        self::assertNotNull(WatermarkText::validate('   '));
        self::assertNotNull(WatermarkText::validate(str_repeat('a', WatermarkText::MAX_LENGTH + 1)));
        self::assertNotNull(WatermarkText::validate('Buyer: {buyerEmail}'));
    }

    public function testNormalisePositionFallsBackToFooter(): void
    {
        self::assertSame('header', WatermarkText::normalisePosition('Header'));
        self::assertSame('diagonal', WatermarkText::normalisePosition(' diagonal '));
        self::assertSame('footer', WatermarkText::normalisePosition('footer'));
        self::assertSame('footer', WatermarkText::normalisePosition('sideways'));
        self::assertSame('footer', WatermarkText::normalisePosition(null));
    }

    public function testResolvePositionPrefersProductOverride(): void
    {
        self::assertSame('diagonal', WatermarkText::resolvePosition('footer', 'diagonal'));
        self::assertSame('header', WatermarkText::resolvePosition('diagonal', 'Header'));
        self::assertSame('diagonal', WatermarkText::resolvePosition('diagonal', null));
        self::assertSame('diagonal', WatermarkText::resolvePosition('diagonal', ''));
        self::assertSame('footer', WatermarkText::resolvePosition('invalid', 'also-invalid'));
    }

    public function testValidatePagesAcceptsSinglesListsRangesAndAll(): void
    {
        self::assertNull(WatermarkText::validatePages(''));
        self::assertNull(WatermarkText::validatePages('   '));
        self::assertNull(WatermarkText::validatePages('all'));
        self::assertNull(WatermarkText::validatePages('ALL'));
        self::assertNull(WatermarkText::validatePages('1'));
        self::assertNull(WatermarkText::validatePages('1, 3, 5'));
        self::assertNull(WatermarkText::validatePages('2-5'));
        self::assertNull(WatermarkText::validatePages('1, 3 - 6, 10'));

        self::assertNotNull(WatermarkText::validatePages('0'));
        self::assertNotNull(WatermarkText::validatePages('0-3'));
        self::assertNotNull(WatermarkText::validatePages('5-2'));
        self::assertNotNull(WatermarkText::validatePages('1,,2'));
        self::assertNotNull(WatermarkText::validatePages('1,'));
        self::assertNotNull(WatermarkText::validatePages('1-'));
        self::assertNotNull(WatermarkText::validatePages('first'));
        self::assertNotNull(WatermarkText::validatePages(str_repeat('1,', 70) . '1'));
    }

    public function testShouldWatermarkPageMatchesSpec(): void
    {
        // Blank or "all" matches every positive page
        self::assertTrue(WatermarkText::shouldWatermarkPage(1, ''));
        self::assertTrue(WatermarkText::shouldWatermarkPage(42, 'all'));
        self::assertFalse(WatermarkText::shouldWatermarkPage(0, ''));

        // Single, list, and range
        self::assertTrue(WatermarkText::shouldWatermarkPage(1, '1, 3-5, 8'));
        self::assertFalse(WatermarkText::shouldWatermarkPage(2, '1, 3-5, 8'));
        self::assertTrue(WatermarkText::shouldWatermarkPage(3, '1, 3-5, 8'));
        self::assertTrue(WatermarkText::shouldWatermarkPage(4, '1, 3-5, 8'));
        self::assertTrue(WatermarkText::shouldWatermarkPage(5, '1, 3-5, 8'));
        self::assertFalse(WatermarkText::shouldWatermarkPage(6, '1, 3-5, 8'));
        self::assertTrue(WatermarkText::shouldWatermarkPage(8, '1, 3-5, 8'));
    }

    public function testResolvePagesPrefersProductOverrideAndSupportsAll(): void
    {
        self::assertSame('1, 3-5', WatermarkText::resolvePages('1', '1, 3-5'));
        self::assertSame('1', WatermarkText::resolvePages('1', null));
        self::assertSame('1', WatermarkText::resolvePages('1', '   '));
        self::assertSame('', WatermarkText::resolvePages('1-3', 'all'));
        self::assertSame('', WatermarkText::resolvePages('ALL', null));
    }
}
