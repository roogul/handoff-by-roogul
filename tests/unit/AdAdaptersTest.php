<?php

declare(strict_types=1);

namespace roogul\handoff\tests\unit;

use PHPUnit\Framework\TestCase;
use roogul\handoff\ads\AdSendResult;
use roogul\handoff\ads\Ga4Adapter;
use roogul\handoff\ads\MetaAdapter;
use roogul\handoff\domain\AdPurchase;
use roogul\handoff\domain\AdTracking;

final class AdAdaptersTest extends TestCase
{
    private function purchase(?AdTracking $tracking = null, ?int $occurredAt = null): AdPurchase
    {
        return new AdPurchase(
            reference: 'RGL-7K3F9Q',
            email: 'buyer@example.com',
            amountTotal: 1299,
            amountTax: 0,
            currency: 'GBP',
            occurredAt: $occurredAt ?? time() - 30,
            items: [['id' => '12', 'name' => 'Ebook', 'amount' => 1299]],
            tracking: $tracking ?? new AdTracking(
                gaClientId: '1234567890.1712345678',
                ip: '203.0.113.9',
                userAgent: 'Mozilla/5.0',
            ),
            sourceUrl: 'https://shop.test/p',
        );
    }

    /** @param array{0: int, 1: string}|\Throwable $reply */
    private function transport(array|\Throwable $reply, array &$calls): callable
    {
        return function (string $url, array $json, array $query) use ($reply, &$calls): array {
            $calls[] = ['url' => $url, 'json' => $json, 'query' => $query];
            if ($reply instanceof \Throwable) {
                throw $reply;
            }

            return $reply;
        };
    }

    public function testMetaSuccess(): void
    {
        $calls = [];
        $adapter = new MetaAdapter('123456789', 'TOKEN', null, $this->transport([200, '{"events_received":1}'], $calls));

        $result = $adapter->send($this->purchase());

        self::assertSame(AdSendResult::SENT, $result->status);
        self::assertSame(200, $result->httpStatus);
        self::assertCount(1, $calls);
    }

    public function testMetaTokenTravelsInTheBodyNeverTheUrl(): void
    {
        $calls = [];
        (new MetaAdapter('123456789', 'TOKEN', null, $this->transport([200, '{"events_received":1}'], $calls)))->send($this->purchase());

        self::assertSame('https://graph.facebook.com/' . MetaAdapter::GRAPH_VERSION . '/123456789/events', $calls[0]['url']);
        self::assertStringNotContainsString('TOKEN', $calls[0]['url']);
        self::assertSame([], $calls[0]['query']);
        self::assertSame('TOKEN', $calls[0]['json']['access_token']);
        self::assertSame('Purchase', $calls[0]['json']['data'][0]['event_name']);
        self::assertArrayNotHasKey('test_event_code', $calls[0]['json']);
    }

    public function testMetaTestEventCodeIsIncludedWhenSet(): void
    {
        $calls = [];
        (new MetaAdapter('123456789', 'TOKEN', 'TEST123', $this->transport([200, '{"events_received":1}'], $calls)))->send($this->purchase());

        self::assertSame('TEST123', $calls[0]['json']['test_event_code']);
    }

    public function testMetaZeroEventsReceivedIsAFailureNotASuccess(): void
    {
        $calls = [];
        $result = (new MetaAdapter('1', 'T', null, $this->transport([200, '{"events_received":0}'], $calls)))->send($this->purchase());

        self::assertSame(AdSendResult::FAILED, $result->status);
    }

    public function testMetaPermanentErrorIsNotRetried(): void
    {
        $calls = [];
        $body = '{"error":{"message":"Invalid OAuth access token.","code":190,"fbtrace_id":"AbC123"}}';
        $result = (new MetaAdapter('1', 'T', null, $this->transport([400, $body], $calls)))->send($this->purchase());

        self::assertSame(AdSendResult::FAILED, $result->status);
        self::assertSame(400, $result->httpStatus);
        self::assertStringContainsString('code 190', (string)$result->detail);
        self::assertStringContainsString('AbC123', (string)$result->detail);
    }

    public function testMetaRateLimitAndServerErrorsAreRetried(): void
    {
        foreach ([
            [429, '{}'],
            [500, ''],
            [503, 'Service Unavailable'],
            [400, '{"error":{"message":"Application request limit reached","code":4}}'],
            [400, '{"error":{"message":"Temporary issue","code":2}}'],
        ] as $reply) {
            $calls = [];
            $result = (new MetaAdapter('1', 'T', null, $this->transport($reply, $calls)))->send($this->purchase());

            self::assertSame(AdSendResult::RETRY, $result->status, (string)$reply[0] . ' ' . $reply[1]);
        }
    }

    public function testTransportFailuresAreRetried(): void
    {
        $calls = [];
        $meta = (new MetaAdapter('1', 'T', null, $this->transport(new \RuntimeException('Request failed: timed out'), $calls)))->send($this->purchase());
        $ga4 = (new Ga4Adapter('G-ABC123XYZ', 'S', true, $this->transport(new \RuntimeException('Request failed: timed out'), $calls)))->send($this->purchase());

        self::assertSame(AdSendResult::RETRY, $meta->status);
        self::assertSame(AdSendResult::RETRY, $ga4->status);
    }

    public function testMetaSkipsInsteadOfSendingWhenItCannotMatchTheBuyer(): void
    {
        $calls = [];
        $adapter = new MetaAdapter('1', 'T', null, $this->transport([200, '{"events_received":1}'], $calls));

        $result = $adapter->send($this->purchase(AdTracking::empty()));

        self::assertSame(AdSendResult::SKIPPED, $result->status);
        self::assertSame('no_client_user_agent', $result->detail);
        self::assertSame([], $calls, 'no request may be made for a skipped event');
    }

    public function testMetaSkipsEventsTooOldToAccept(): void
    {
        $calls = [];
        $adapter = new MetaAdapter('1', 'T', null, $this->transport([200, '{"events_received":1}'], $calls));

        $result = $adapter->send($this->purchase(null, time() - 8 * 86400));

        self::assertSame(AdSendResult::SKIPPED, $result->status);
        self::assertSame('event_too_old', $result->detail);
        self::assertSame([], $calls);
    }

    public function testGa4SecretTravelsInTheQueryAndEuEndpointIsUsed(): void
    {
        $calls = [];
        $result = (new Ga4Adapter('G-ABC123XYZ', 'SECRET', true, $this->transport([204, ''], $calls)))->send($this->purchase());

        self::assertSame(AdSendResult::SENT, $result->status);
        self::assertSame(Ga4Adapter::ENDPOINT_EU, $calls[0]['url']);
        self::assertSame(['measurement_id' => 'G-ABC123XYZ', 'api_secret' => 'SECRET'], $calls[0]['query']);
        self::assertStringNotContainsString('SECRET', (string)json_encode($calls[0]['json']));
        self::assertSame('GRANTED', $calls[0]['json']['consent']['ad_user_data']);
    }

    public function testGa4GlobalEndpoint(): void
    {
        $calls = [];
        (new Ga4Adapter('G-ABC123XYZ', 'SECRET', false, $this->transport([204, ''], $calls)))->send($this->purchase());

        self::assertSame(Ga4Adapter::ENDPOINT_GLOBAL, $calls[0]['url']);
    }

    public function testGa4StatusClassification(): void
    {
        foreach ([[400, AdSendResult::FAILED], [403, AdSendResult::FAILED], [429, AdSendResult::RETRY], [503, AdSendResult::RETRY]] as [$status, $expected]) {
            $calls = [];
            $result = (new Ga4Adapter('G-ABC123XYZ', 'S', true, $this->transport([$status, ''], $calls)))->send($this->purchase());

            self::assertSame($expected, $result->status, (string)$status);
        }
    }

    public function testGa4SkipsWithoutAClientId(): void
    {
        $calls = [];
        $adapter = new Ga4Adapter('G-ABC123XYZ', 'S', true, $this->transport([204, ''], $calls));

        $result = $adapter->send($this->purchase(new AdTracking(ip: '203.0.113.9', userAgent: 'UA')));

        self::assertSame(AdSendResult::SKIPPED, $result->status);
        self::assertSame('no_ga_client_id', $result->detail);
        self::assertSame([], $calls);
    }
}
