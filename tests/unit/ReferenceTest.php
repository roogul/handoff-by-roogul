<?php

declare(strict_types=1);

namespace roogul\handoff\tests\unit;

use PHPUnit\Framework\TestCase;
use roogul\handoff\domain\Reference;

final class ReferenceTest extends TestCase
{
    public function testRandomGenerationSupportsDefaultCustomAndBlankPrefix(): void
    {
        $default = Reference::generate();
        self::assertTrue(Reference::isValid($default));
        self::assertStringStartsWith('RGL-', $default);

        $custom = Reference::generate('JP-');
        self::assertTrue(Reference::isValid($custom, 'JP-'));
        self::assertStringStartsWith('JP-', $custom);

        $trimmed = Reference::generate('  ORD-  ');
        self::assertTrue(Reference::isValid($trimmed, 'ORD-'));

        $blank = Reference::generate('');
        self::assertTrue(Reference::isValid($blank, ''));
        self::assertSame(6, strlen($blank));
    }

    public function testIncrementingSequenceFormatsWithPaddingAndOverflow(): void
    {
        self::assertSame('RGL-0001', Reference::formatSequence(1));
        self::assertSame('JP-0042', Reference::formatSequence(42, 'JP-', 4));
        self::assertSame('JP-1001', Reference::formatSequence(1001, 'JP-', 4));
        // Numbers wider than padLength grow naturally without truncation.
        self::assertSame('JP-12345', Reference::formatSequence(12345, 'JP-', 4));
        // Pad length 1 means no leading zeros.
        self::assertSame('ORD-7', Reference::formatSequence(7, 'ORD-', 1));
        // Blank prefix works.
        self::assertSame('0009', Reference::formatSequence(9, '', 4));
        // Non-positive numbers clamp to 1.
        self::assertSame('RGL-0001', Reference::formatSequence(0));
    }

    public function testPrefixValidation(): void
    {
        self::assertTrue(Reference::isValidPrefix(''));
        self::assertTrue(Reference::isValidPrefix('RGL-'));
        self::assertTrue(Reference::isValidPrefix('JP_2026-'));
        self::assertTrue(Reference::isValidPrefix(str_repeat('A', Reference::MAX_PREFIX_LENGTH)));

        self::assertFalse(Reference::isValidPrefix(str_repeat('A', Reference::MAX_PREFIX_LENGTH + 1)));
        self::assertFalse(Reference::isValidPrefix('JP 2026'));
        self::assertFalse(Reference::isValidPrefix('JP#'));
        self::assertFalse(Reference::isValidPrefix('JP/'));
    }

    public function testPreviewMatchesFormat(): void
    {
        self::assertSame('JP-7K3F9Q', Reference::preview(Reference::FORMAT_RANDOM, 'JP-', 100, 4));
        self::assertSame('JP-0100', Reference::preview(Reference::FORMAT_INCREMENTING, 'JP-', 100, 4));
        self::assertSame('1000', Reference::preview(Reference::FORMAT_INCREMENTING, '', 1000, 1));
    }
}
