<?php

declare(strict_types=1);

namespace roogul\handoff\tests\unit;

use PHPUnit\Framework\TestCase;
use roogul\handoff\domain\CrmTags;

final class CrmTagsTest extends TestCase
{
    public function testFromStringSplitsTrimsLowercasesAndDedupes(): void
    {
        self::assertSame(['vip', 'ebook'], CrmTags::fromString('VIP, ebook ,, vip'));
    }

    public function testFromStringCollapsesInnerWhitespace(): void
    {
        self::assertSame(['lead magnet'], CrmTags::fromString('  Lead    Magnet  '));
    }

    public function testEmptyInputGivesNoTags(): void
    {
        self::assertSame([], CrmTags::fromString(''));
        self::assertSame([], CrmTags::fromString(' , , '));
    }

    public function testFromStoredAcceptsJsonAndArrays(): void
    {
        self::assertSame(['a b', 'c'], CrmTags::fromStored('["A b","  ","c"]'));
        self::assertSame(['c'], CrmTags::fromStored(['C', 3, null]));
        self::assertSame([], CrmTags::fromStored(null));
        self::assertSame([], CrmTags::fromStored('not json'));
    }

    public function testMergeKeepsOrderAndRemovesDuplicatesAcrossLists(): void
    {
        self::assertSame(
            ['newsletter', 'ebook', 'course'],
            CrmTags::merge(['newsletter', 'ebook'], ['Ebook', 'course'], []),
        );
    }
}
