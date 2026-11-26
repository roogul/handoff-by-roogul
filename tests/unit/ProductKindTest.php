<?php

declare(strict_types=1);

namespace roogul\handoff\tests\unit;

use PHPUnit\Framework\TestCase;
use roogul\handoff\domain\ProductKind;

final class ProductKindTest extends TestCase
{
    public function testUnknownOrMissingKindIsADownload(): void
    {
        self::assertSame(ProductKind::DOWNLOAD, ProductKind::normalise(null));
        self::assertSame(ProductKind::DOWNLOAD, ProductKind::normalise(''));
        self::assertSame(ProductKind::DOWNLOAD, ProductKind::normalise('ebook'));
        self::assertSame(ProductKind::SESSION, ProductKind::normalise('session'));
    }

    public function testOnlyDownloadsRequireFiles(): void
    {
        self::assertTrue(ProductKind::requiresFiles(ProductKind::DOWNLOAD));
        self::assertFalse(ProductKind::requiresFiles(ProductKind::SESSION));
    }

    public function testSingleKindAllowsOnlyOneKindPerCheckout(): void
    {
        self::assertTrue(ProductKind::singleKind([]));
        self::assertTrue(ProductKind::singleKind(['download', 'download']));
        self::assertTrue(ProductKind::singleKind(['session']));
        self::assertFalse(ProductKind::singleKind(['download', 'session']));
    }
}
