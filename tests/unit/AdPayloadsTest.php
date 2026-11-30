<?php

declare(strict_types=1);

namespace roogul\handoff\tests\unit;

use PHPUnit\Framework\TestCase;
use roogul\handoff\ads\AdHttp;
use roogul\handoff\ads\AdSendResult;
use roogul\handoff\domain\AdHash;
use roogul\handoff\domain\AdPurchase;
use roogul\handoff\domain\AdTracking;
use roogul\handoff\domain\Ga4Payload;
use roogul\handoff\domain\MetaPayload;
use roogul\handoff\domain\Money;

final class AdPayloadsTest extends TestCase
{
    private const NOW = 1761742800;

    private function purchase(?AdTracking $tracking = null, string $currency = 'GBP', int $age = 60, string $email = 'Buyer@Example.com'): AdPurchase
    {
        return new AdPurchase(
            reference: 'RGL-7K3F9Q',
            email: $email,
            amountTotal: 1299,
            amountTax: 217,
            currency: $currency,
            occurredAt: self::NOW - $age,
            items: [
                ['id' => '12', 'name' => 'Ebook', 'amount' => 999],
                ['id' => null, 'name' => 'Extra', 'amount' => 300],
            ],
            tracking: $tracking ?? new AdTracking(
                fbp: 'fb.1.1596403881668.1116446470',
                fbc: 'fb.1.1554763741205.AbCd',
                gaClientId: '1234567890.1712345678',
                gaSessionId: '1712345999',
                ip: '203.0.113.9',
                userAgent: 'Mozilla/5.0',
                sourceUrl: 'https://shop.test/products/ebook',
            ),
            sourceUrl: 'https://shop.test/products/ebook',
        );
    }

    public function testMetaHashesEmailLikeMetasOwnExample(): void
    {
        // From Meta's customer information parameters documentation.
        self::assertSame(
            '62a14e44f765419d10fea99367361a727c12365e2520f32218d505ed9aa0f62f',
            AdHash::emailForMeta('John_Smith@gmail.com'),
        );
        self::assertSame(AdHash::emailForMeta('a@b.co'), AdHash::emailForMeta("  A@B.CO \n"));
    }

    public function testGoogleDropsDotsOnlyForGmail(): void
    {
        self::assertSame(AdHash::emailForGoogle('johnsmith@gmail.com'), AdHash::emailForGoogle('John.Smith@Gmail.com'));
        self::assertSame(AdHash::emailForGoogle('johnsmith@googlemail.com'), AdHash::emailForGoogle('john.smith@googlemail.com'));
        self::assertNotSame(AdHash::emailForGoogle('johnsmith@example.com'), AdHash::emailForGoogle('john.smith@example.com'));
    }

    public function testInvalidEmailsDoNotHash(): void
    {
        foreach (['', 'nope', '@example.com', 'a@'] as $bad) {
            self::assertNull(AdHash::emailForMeta($bad), $bad);
            self::assertNull(AdHash::emailForGoogle($bad), $bad);
        }
    }

    public function testMetaEventShape(): void
    {
        $event = MetaPayload::event($this->purchase());

        self::assertSame('Purchase', $event['event_name']);
        self::assertSame('RGL-7K3F9Q', $event['event_id']);
        self::assertSame('website', $event['action_source']);
        self::assertSame(self::NOW - 60, $event['event_time']);
        self::assertSame('https://shop.test/products/ebook', $event['event_source_url']);
        self::assertSame(AdHash::emailForMeta('buyer@example.com'), $event['user_data']['em'][0]);
        self::assertSame('203.0.113.9', $event['user_data']['client_ip_address']);
        self::assertSame('Mozilla/5.0', $event['user_data']['client_user_agent']);
        self::assertSame('fb.1.1596403881668.1116446470', $event['user_data']['fbp']);
        self::assertSame('fb.1.1554763741205.AbCd', $event['user_data']['fbc']);
        self::assertSame(12.99, $event['custom_data']['value']);
        self::assertSame('GBP', $event['custom_data']['currency']);
        self::assertSame('RGL-7K3F9Q', $event['custom_data']['order_id']);
        self::assertSame(['12'], $event['custom_data']['content_ids']);
    }

    public function testMetaLimitedDataUseIsExplicitlyOff(): void
    {
        $event = MetaPayload::event($this->purchase());

        self::assertArrayHasKey('data_processing_options', $event);
        self::assertSame([], $event['data_processing_options']);
        self::assertArrayNotHasKey('data_processing_options_country', $event);
    }

    public function testMetaNeverSendsTheRawEmail(): void
    {
        $json = (string)json_encode(MetaPayload::event($this->purchase()));

        self::assertStringNotContainsStringIgnoringCase('buyer@example.com', $json);
        self::assertStringNotContainsStringIgnoringCase('example.com', $json);
    }

    public function testMetaOmitsIdentifiersItDoesNotHave(): void
    {
        $event = MetaPayload::event($this->purchase(new AdTracking(ip: '203.0.113.9', userAgent: 'UA')));

        self::assertArrayNotHasKey('fbp', $event['user_data']);
        self::assertArrayNotHasKey('fbc', $event['user_data']);
    }

    public function testMetaNeedsAUserAgentEmailAndAFreshEvent(): void
    {
        self::assertNull(MetaPayload::unmet($this->purchase(), self::NOW));
        self::assertSame('no_client_user_agent', MetaPayload::unmet($this->purchase(AdTracking::empty()), self::NOW));
        self::assertSame('no_email', MetaPayload::unmet($this->purchase(email: 'nope'), self::NOW));
        self::assertSame(
            'event_too_old',
            MetaPayload::unmet($this->purchase(age: MetaPayload::MAX_AGE_SECONDS + 10), self::NOW),
        );
    }

    public function testGa4BodyCarriesConsentAndHashedEmail(): void
    {
        $body = Ga4Payload::body($this->purchase());

        self::assertSame('1234567890.1712345678', $body['client_id']);
        self::assertSame('GRANTED', $body['consent']['ad_user_data']);
        self::assertSame('GRANTED', $body['consent']['ad_personalization']);
        self::assertSame([AdHash::emailForGoogle('buyer@example.com')], $body['user_data']['sha256_email_address']);
        self::assertSame((self::NOW - 60) * 1000000, $body['timestamp_micros']);
        self::assertSame('203.0.113.9', $body['ip_override']);

        $event = $body['events'][0];
        self::assertSame('purchase', $event['name']);
        self::assertSame('RGL-7K3F9Q', $event['params']['transaction_id']);
        self::assertSame(12.99, $event['params']['value']);
        self::assertSame(2.17, $event['params']['tax']);
        self::assertSame('GBP', $event['params']['currency']);
        self::assertSame(1712345999, $event['params']['session_id']);
        self::assertCount(2, $event['params']['items']);
        self::assertSame('12', $event['params']['items'][0]['item_id']);
        self::assertArrayNotHasKey('item_id', $event['params']['items'][1]);
    }

    public function testGa4NeverSendsTheRawEmailOrAGclid(): void
    {
        $json = (string)json_encode(Ga4Payload::body($this->purchase()));

        self::assertStringNotContainsStringIgnoringCase('buyer@example.com', $json);
        self::assertStringNotContainsString('gclid', $json);
    }

    public function testGa4NeedsAClientIdAndAFreshEvent(): void
    {
        self::assertNull(Ga4Payload::unmet($this->purchase(), self::NOW));
        self::assertSame('no_ga_client_id', Ga4Payload::unmet($this->purchase(AdTracking::empty()), self::NOW));
        self::assertSame(
            'event_too_old',
            Ga4Payload::unmet($this->purchase(age: Ga4Payload::MAX_AGE_SECONDS + 10), self::NOW),
        );
    }

    public function testGa4OmitsSessionIdWhenUnknown(): void
    {
        $body = Ga4Payload::body($this->purchase(new AdTracking(gaClientId: '1.2')));

        self::assertArrayNotHasKey('session_id', $body['events'][0]['params']);
        self::assertArrayNotHasKey('ip_override', $body);
    }

    public function testValuesUseMajorUnitsAndRespectZeroDecimalCurrencies(): void
    {
        self::assertSame(12.99, Money::toMajor(1299, 'GBP'));
        self::assertSame(0.05, Money::toMajor(5, 'EUR'));
        self::assertSame(1299.0, Money::toMajor(1299, 'JPY'));

        $event = MetaPayload::event($this->purchase(currency: 'JPY'));
        self::assertSame(1299.0, $event['custom_data']['value']);
    }

    public function testSecretsAreScrubbedFromErrorText(): void
    {
        $url = 'cURL error 28: timed out for https://www.google-analytics.com/mp/collect?measurement_id=G-ABC123XYZ&api_secret=s3cr3t-value&x=1';
        $scrubbed = AdHttp::scrub($url);

        self::assertStringNotContainsString('s3cr3t-value', $scrubbed);
        self::assertStringContainsString('api_secret=***', $scrubbed);

        $json = AdHttp::scrub('{"access_token":"EAAB-token","x":1}');
        self::assertStringNotContainsString('EAAB-token', $json);
    }

    public function testScrubbedTextIsCapped(): void
    {
        self::assertLessThanOrEqual(255, mb_strlen(AdHttp::scrub(str_repeat('x', 1000))));
    }

    public function testResultsClassifyAndGiveUp(): void
    {
        self::assertTrue(AdSendResult::retry(503, 'down')->isRetry());
        self::assertFalse(AdSendResult::failed(400, 'bad')->isRetry());
        self::assertSame(AdSendResult::SKIPPED, AdSendResult::skipped('no_marketing_consent')->status);

        $gaveUp = AdSendResult::retry(503, 'down')->givingUp(3);
        self::assertSame(AdSendResult::FAILED, $gaveUp->status);
        self::assertStringContainsString('3 attempts', (string)$gaveUp->detail);
        self::assertSame(503, $gaveUp->httpStatus);
    }
}
