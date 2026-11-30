<?php

declare(strict_types=1);

namespace roogul\handoff\tests\unit;

use PHPUnit\Framework\TestCase;
use roogul\handoff\domain\ConsentCookie;

final class ConsentCookieTest extends TestCase
{
    private function cookie(array $categories, int $version = 1, int $millis = 1761742800000): string
    {
        return (string)json_encode(['v' => $version, 'c' => $categories, 't' => $millis]);
    }

    public function testGrantedWhenTheCategoryIsInTheCookie(): void
    {
        $state = ConsentCookie::read($this->cookie(['analytics', 'marketing']), 'marketing', 1);

        self::assertTrue($state->granted);
        self::assertSame(1761742800, $state->decidedAt);
    }

    public function testDeniedWhenTheCategoryIsMissing(): void
    {
        self::assertFalse(ConsentCookie::read($this->cookie(['analytics']), 'marketing', 1)->granted);
        self::assertFalse(ConsentCookie::read($this->cookie([]), 'marketing', 1)->granted);
    }

    public function testDeniedWhenThereIsNoCookie(): void
    {
        self::assertFalse(ConsentCookie::read(null, 'marketing')->granted);
        self::assertFalse(ConsentCookie::read('', 'marketing')->granted);
        self::assertFalse(ConsentCookie::read(['marketing'], 'marketing')->granted);
    }

    public function testAnOlderConsentVersionIsNotValidConsent(): void
    {
        // Consent by ROOGUL re-prompts when its version is bumped, so the old choice no longer counts.
        self::assertFalse(ConsentCookie::read($this->cookie(['marketing'], 1), 'marketing', 2)->granted);
        self::assertTrue(ConsentCookie::read($this->cookie(['marketing'], 2), 'marketing', 2)->granted);
    }

    public function testVersionIsIgnoredWhenNoneIsRequired(): void
    {
        self::assertTrue(ConsentCookie::read($this->cookie(['marketing'], 7), 'marketing')->granted);
    }

    public function testMalformedCookiesAreDenied(): void
    {
        self::assertFalse(ConsentCookie::read('not json', 'marketing')->granted);
        self::assertFalse(ConsentCookie::read('"marketing"', 'marketing')->granted);
        self::assertFalse(ConsentCookie::read('{"v":1,"c":"marketing"}', 'marketing', 1)->granted);
        self::assertFalse(ConsentCookie::read('{"c":["marketing"]}', 'marketing', 1)->granted);
        self::assertFalse(ConsentCookie::read(str_repeat('a', 5000), 'marketing')->granted);
    }

    public function testNeedsAnExactCategoryMatch(): void
    {
        self::assertFalse(ConsentCookie::read($this->cookie(['marketing-extra']), 'marketing', 1)->granted);
        self::assertFalse(ConsentCookie::read($this->cookie(['Marketing']), 'marketing', 1)->granted);
        self::assertFalse(ConsentCookie::read($this->cookie(['marketing']), '', 1)->granted);
    }

    public function testAStillUrlEncodedCookieIsAccepted(): void
    {
        $encoded = rawurlencode($this->cookie(['marketing']));

        self::assertTrue(ConsentCookie::read($encoded, 'marketing', 1)->granted);
    }

    public function testTimestampAcceptsSecondsAndRejectsGarbage(): void
    {
        self::assertSame(1761742800, ConsentCookie::read($this->cookie(['marketing'], 1, 1761742800), 'marketing')->decidedAt);
        self::assertNull(ConsentCookie::read($this->cookie(['marketing'], 1, -5), 'marketing')->decidedAt);
        self::assertNull(ConsentCookie::read('{"v":1,"c":["marketing"],"t":"soon"}', 'marketing')->decidedAt);
    }
}
