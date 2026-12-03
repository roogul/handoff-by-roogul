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
}
