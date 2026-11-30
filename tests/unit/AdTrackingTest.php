<?php

declare(strict_types=1);

namespace roogul\handoff\tests\unit;

use PHPUnit\Framework\TestCase;
use roogul\handoff\domain\AdTracking;

final class AdTrackingTest extends TestCase
{
    private const COOKIES = [
        '_fbp' => 'fb.1.1596403881668.1116446470',
        '_fbc' => 'fb.1.1554763741205.AbCdEfGhIjKlMnOpQrStUvWxYz1234567890',
        '_ga' => 'GA1.1.1234567890.1712345678',
        '_ga_ABC123XYZ' => 'GS1.1.1712345999.3.1.1712346000.0.0.0',
    ];

    public function testCapturesValidIdentifiers(): void
    {
        $tracking = AdTracking::fromCookies(
            self::COOKIES,
            '203.0.113.9',
            'Mozilla/5.0 (X11; Linux x86_64)',
            'https://shop.test/products/ebook?utm_source=x#top',
            'G-ABC123XYZ',
        );

        self::assertSame('fb.1.1596403881668.1116446470', $tracking->fbp);
        self::assertSame('fb.1.1554763741205.AbCdEfGhIjKlMnOpQrStUvWxYz1234567890', $tracking->fbc);
        self::assertSame('1234567890.1712345678', $tracking->gaClientId);
        self::assertSame('1712345999', $tracking->gaSessionId);
        self::assertSame('203.0.113.9', $tracking->ip);
        self::assertSame('Mozilla/5.0 (X11; Linux x86_64)', $tracking->userAgent);
    }

    public function testSourceUrlLosesItsQueryStringAndFragment(): void
    {
        $tracking = AdTracking::fromCookies([], null, null, 'https://shop.test:8443/products/ebook?token=secret&utm=1#x');

        self::assertSame('https://shop.test:8443/products/ebook', $tracking->sourceUrl);
    }

    public function testMalformedValuesAreDropped(): void
    {
        $tracking = AdTracking::fromCookies(
            [
                '_fbp' => '<script>alert(1)</script>',
                '_fbc' => 'fb.1.nope.abc',
                '_ga' => 'GA1.1.not-a-number',
                '_ga_ABC123XYZ' => 'GS1.1.abc.1',
            ],
            'not an ip',
            "   \x00\x01  ",
            'javascript:alert(1)',
            'G-ABC123XYZ',
        );

        self::assertSame([], $tracking->toArray());
    }

    public function testNoGa4MeasurementIdMeansNoSessionId(): void
    {
        $tracking = AdTracking::fromCookies(self::COOKIES, null, null, null, null);

        self::assertNull($tracking->gaSessionId);
        self::assertSame('1234567890.1712345678', $tracking->gaClientId);
    }

    public function testReadsTheNewerGs2SessionCookieFormat(): void
    {
        $tracking = AdTracking::fromCookies(
            ['_ga_ABC123XYZ' => 'GS2.1.s1712345999$o3$g1$t1712346000$j0$l0$h0'],
            null,
            null,
            null,
            'G-ABC123XYZ',
        );

        self::assertSame('1712345999', $tracking->gaSessionId);
    }

    public function testIgnoresNonStringCookieValues(): void
    {
        $tracking = AdTracking::fromCookies(['_fbp' => ['fb.1.1596403881668.1']], null, null, null);

        self::assertNull($tracking->fbp);
    }

    public function testLongUserAgentIsTruncated(): void
    {
        $tracking = AdTracking::fromCookies([], null, str_repeat('A', 2000), null);

        self::assertSame(512, strlen((string)$tracking->userAgent));
    }

    public function testRoundTripsThroughStorage(): void
    {
        $original = AdTracking::fromCookies(self::COOKIES, '2001:db8::1', 'UA', 'https://shop.test/p', 'G-ABC123XYZ');

        self::assertEquals($original, AdTracking::fromArray($original->toArray()));
    }

    public function testStoredValuesAreValidatedAgainWhenReadBack(): void
    {
        $tracking = AdTracking::fromArray([
            'fbp' => 'tampered',
            'gaClientId' => 'GA1.1.1.1',
            'ip' => '203.0.113.9',
            'userAgent' => 123,
        ]);

        self::assertNull($tracking->fbp);
        self::assertNull($tracking->gaClientId);
        self::assertNull($tracking->userAgent);
        self::assertSame('203.0.113.9', $tracking->ip);
    }

    public function testEmptyTrackingHasNothingToStore(): void
    {
        self::assertSame([], AdTracking::empty()->toArray());
    }
}
