<?php

declare(strict_types=1);

namespace roogul\handoff\tests\unit;

use PHPUnit\Framework\TestCase;
use roogul\handoff\domain\ConsentDecision;
use roogul\handoff\domain\DownloadPolicy;
use roogul\handoff\domain\Entitlement;
use roogul\handoff\domain\Money;
use roogul\handoff\domain\PricePlan;
use roogul\handoff\domain\Reference;
use roogul\handoff\domain\RefundPolicy;
use roogul\handoff\domain\ResendResponse;
use roogul\handoff\domain\SaleSchedule;
use roogul\handoff\domain\Secret;
use roogul\handoff\domain\ThanksGate;
use roogul\handoff\domain\Token;
use DateTimeImmutable;

final class DomainTest extends TestCase
{
    public function testMoneyFormatsGbpAndRejectsGarbage(): void
    {
        self::assertSame(1200, Money::toMinor('12.00', 'GBP'));
        self::assertSame(1, Money::toMinor('0.01', 'GBP'));
        self::assertSame(500, Money::toMinor('500', 'JPY'));
        self::assertSame('£12.00', Money::format(1200, 'GBP'));
        self::assertSame('JPY 500', Money::format(500, 'JPY'));
        $this->expectException(\InvalidArgumentException::class);
        Money::toMinor('twelve', 'GBP');
    }

    public function testTokensAreUrlSafeAndHashed(): void
    {
        $token = Token::generate();
        self::assertMatchesRegularExpression('/^[A-Za-z0-9_-]+$/', $token);
        self::assertGreaterThanOrEqual(32, strlen(base64_decode(strtr($token, '-_', '+/'), true) ?: ''));
        self::assertSame(64, strlen(Token::hash($token)));
        self::assertNotSame($token, Token::hash($token));
        self::assertTrue(Token::matches(Token::hash($token), $token));
        self::assertFalse(Token::matches(Token::hash($token), $token . 'x'));
    }

    public function testThanksGateIsShortLivedAndBoundToOrder(): void
    {
        $key = 'unit-test-security-key';
        $gate = ThanksGate::issue(42, 3600, $key);
        self::assertMatchesRegularExpression('/^[A-Za-z0-9_-]+$/', $gate);
        self::assertSame(42, ThanksGate::orderId($gate, $key));
        self::assertNull(ThanksGate::orderId($gate, 'wrong-key'));
        self::assertNull(ThanksGate::orderId('not-a-gate', $key));
        self::assertNull(ThanksGate::orderId(ThanksGate::issue(42, -10, $key), $key));
    }

    public function testSecretSealsAsBase64TextAndOpensSafely(): void
    {
        $key = 'unit-test-security-key';
        $token = Token::generate();
        $sealed = Secret::seal($token, $key);

        // Must be pure ASCII base64 so MySQL utf8mb4 strict-mode text columns accept it.
        self::assertMatchesRegularExpression('/^[A-Za-z0-9+\/=]+$/', $sealed);
        self::assertNotSame($token, $sealed);
        self::assertSame($token, Secret::open($sealed, $key));
        self::assertNull(Secret::open($sealed, 'wrong-key'));
        self::assertNull(Secret::open("\x95@|\xFA\xBCi", $key));
        self::assertNull(Secret::open('not!valid!base64', $key));
        self::assertNull(Secret::open('', $key));
        self::assertNull(Secret::open(null, $key));
    }

    public function testReferenceShape(): void
    {
        $reference = Reference::generate();
        self::assertTrue(Reference::isValid($reference));
        self::assertFalse(Reference::isValid('RGL-OOOOOO'));
    }

    public function testDownloadPolicy(): void
    {
        $policy = new DownloadPolicy();
        $now = new \DateTimeImmutable('2026-06-01 12:00:00');
        $allowed = new Entitlement(false, $now->modify('+1 day'), 1, 5, 'paid');
        self::assertTrue($policy->decide($allowed, $now)->allowed);

        self::assertSame('revoked', $policy->decide(new Entitlement(true, $now->modify('+1 day'), 0, 5, 'paid'), $now)->reason);
        self::assertSame('expired', $policy->decide(new Entitlement(false, $now->modify('-1 minute'), 0, 5, 'paid'), $now)->reason);
        self::assertSame('limit', $policy->decide(new Entitlement(false, $now->modify('+1 day'), 5, 5, 'paid'), $now)->reason);
        self::assertSame('order', $policy->decide(new Entitlement(false, $now->modify('+1 day'), 0, 5, 'refunded'), $now)->reason);
        self::assertTrue($policy->decide(new Entitlement(false, $now->modify('+1 day'), 0, 5, 'partially_refunded'), $now)->allowed);
    }

    public function testRefundPolicy(): void
    {
        $policy = new RefundPolicy();
        $full = $policy->decide(1200, 1200, 'keep');
        self::assertSame('refunded', $full->status);
        self::assertTrue($full->revokeGrants);

        $kept = $policy->decide(1200, 100, 'keep');
        self::assertSame('partially_refunded', $kept->status);
        self::assertFalse($kept->revokeGrants);

        $revoked = $policy->decide(1200, 100, 'revoke');
        self::assertTrue($revoked->revokeGrants);
    }

    public function testConsentMustBeAccepted(): void
    {
        self::assertTrue(ConsentDecision::fromStripeConsent('accepted')->fulfil);
        self::assertFalse(ConsentDecision::fromStripeConsent(null)->fulfil);
        self::assertSame('consent_missing', ConsentDecision::fromStripeConsent('declined')->reason);
    }

    public function testPricePlan(): void
    {
        self::assertTrue(PricePlan::needsNewPrice(1200, 'GBP', 'inclusive', 1500, 'GBP', 'inclusive', 'price_123'));
        self::assertTrue(PricePlan::needsNewPrice(1200, 'GBP', 'inclusive', 1200, 'EUR', 'inclusive', 'price_123'));
        self::assertTrue(PricePlan::needsNewPrice(1200, 'GBP', 'inclusive', 1200, 'GBP', 'exclusive', 'price_123'));
        self::assertFalse(PricePlan::needsNewPrice(1200, 'gbp', 'inclusive', 1200, 'GBP', 'inclusive', 'price_123'));
        self::assertTrue(PricePlan::needsNewPrice(null, null, null, 1200, 'GBP', 'inclusive', null));
    }

    public function testResendCopyDoesNotConfirmAPurchase(): void
    {
        self::assertStringContainsString('If an order matches', ResendResponse::MESSAGE);
        self::assertStringNotContainsString('found your order', strtolower(ResendResponse::MESSAGE));
        self::assertStringNotContainsString('no orders', strtolower(ResendResponse::MESSAGE));
    }

    public function testSaleSchedule(): void
    {
        $now = new DateTimeImmutable('2026-06-15 12:00:00');
        self::assertTrue(SaleSchedule::isOnSale(2500, 1800, true, null, null, $now));
        self::assertFalse(SaleSchedule::isOnSale(2500, 1800, false, null, null, $now));
        self::assertFalse(SaleSchedule::isOnSale(2500, 2500, true, null, null, $now));
        self::assertFalse(SaleSchedule::isOnSale(2500, 1800, true, new DateTimeImmutable('2026-07-01'), null, $now));
        self::assertFalse(SaleSchedule::isOnSale(2500, 1800, true, null, new DateTimeImmutable('2026-06-01'), $now));
        self::assertSame(1800, SaleSchedule::effectivePrice(2500, 1800, true, null, null, $now));
        self::assertSame(2500, SaleSchedule::effectivePrice(2500, 1800, false, null, null, $now));
    }
}
