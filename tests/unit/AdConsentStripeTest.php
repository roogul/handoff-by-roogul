<?php

declare(strict_types=1);

namespace roogul\handoff\tests\unit;

use PHPUnit\Framework\TestCase;
use roogul\handoff\stripe\CheckoutLine;
use roogul\handoff\stripe\CheckoutRequest;
use roogul\handoff\stripe\CheckoutSessionBuilder;
use roogul\handoff\stripe\CheckoutSessionData;

final class AdConsentStripeTest extends TestCase
{
    private function params(bool $adConsent, ?int $at = null): array
    {
        return (new CheckoutSessionBuilder())->params(new CheckoutRequest(
            lines: [new CheckoutLine('price_1', 1)],
            entryId: 1,
            siteId: 1,
            consentMessage: 'waiver',
            consentTextVersion: '1',
            successUrl: 'https://example.test/ok?session_id={CHECKOUT_SESSION_ID}',
            cancelUrl: 'https://example.test/cancel',
            allowPromotionCodes: false,
            adConsent: $adConsent,
            adConsentAt: $at,
        ));
    }

    private function session(array $metadata): CheckoutSessionData
    {
        return CheckoutSessionData::fromStripeObject(\Stripe\Checkout\Session::constructFrom([
            'id' => 'cs_ad_1',
            'payment_status' => 'paid',
            'currency' => 'gbp',
            'amount_subtotal' => 1000,
            'amount_total' => 1000,
            'customer_details' => ['email' => 'buyer@example.com'],
            'total_details' => ['amount_tax' => 0],
            'consent' => ['terms_of_service' => 'accepted'],
            'metadata' => $metadata + ['craftEntryId' => '1', 'craftSiteId' => '1', 'consentTextVersion' => '1'],
            'line_items' => ['data' => []],
        ]));
    }

    public function testConsentIsCarriedInMetadataAsAFlagAndTimestampOnly(): void
    {
        $params = $this->params(true, 1761742800);

        self::assertSame('1', $params['metadata']['adConsent']);
        self::assertSame('1761742800', $params['metadata']['adConsentAt']);
        self::assertSame('1', $params['payment_intent_data']['metadata']['adConsent']);
        // Browser identifiers must never be written to Stripe.
        $encoded = (string)json_encode($params['metadata']);
        self::assertStringNotContainsString('fbp', $encoded);
        self::assertStringNotContainsString('userAgent', $encoded);
        self::assertSame(
            ['craftEntryId', 'craftSiteId', 'consentTextVersion', 'craftEntryIds', 'marketingOptIn', 'adConsent', 'adConsentAt'],
            array_keys($params['metadata']),
        );
    }

    public function testNoConsentMeansNoTimestamp(): void
    {
        $params = $this->params(false, 1761742800);

        self::assertSame('0', $params['metadata']['adConsent']);
        self::assertArrayNotHasKey('adConsentAt', $params['metadata']);
    }

    public function testSessionReaderParsesConsent(): void
    {
        $granted = $this->session(['adConsent' => '1', 'adConsentAt' => '1761742800']);
        self::assertTrue($granted->adConsent);
        self::assertSame(1761742800, $granted->adConsentAt);

        $denied = $this->session(['adConsent' => '0', 'adConsentAt' => '1761742800']);
        self::assertFalse($denied->adConsent);
        self::assertNull($denied->adConsentAt);
    }

    public function testOldSessionsWithoutTheFlagCountAsNoConsent(): void
    {
        $legacy = $this->session([]);

        self::assertFalse($legacy->adConsent);
        self::assertNull($legacy->adConsentAt);
    }

    public function testOnlyAnExactOneCountsAsConsent(): void
    {
        foreach (['true', 'yes', 'on', '2', ''] as $value) {
            self::assertFalse($this->session(['adConsent' => $value])->adConsent, $value);
        }
    }

    public function testGarbageTimestampIsIgnored(): void
    {
        self::assertNull($this->session(['adConsent' => '1', 'adConsentAt' => 'yesterday'])->adConsentAt);
    }
}
