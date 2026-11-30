<?php

declare(strict_types=1);

namespace roogul\handoff\ads;

use RuntimeException;
use roogul\handoff\domain\AdPurchase;
use roogul\handoff\domain\Ga4Payload;

/**
 * GA4 Measurement Protocol. Google requires the API secret in the query string.
 *
 * A 2xx only means the request was received. Measurement Protocol does not report malformed or
 * rejected events, so "sent" here is "accepted for processing", not "counted".
 */
final class Ga4Adapter implements AdPlatformInterface
{
    public const ENDPOINT_GLOBAL = 'https://www.google-analytics.com/mp/collect';
    public const ENDPOINT_EU = 'https://region1.google-analytics.com/mp/collect';

    /** @var \Closure(string, array<string, mixed>, array<string, string>): array{0: int, 1: string} */
    private readonly \Closure $post;

    /**
     * @param (callable(string, array<string, mixed>, array<string, string>): array{0: int, 1: string})|null $transport Replaces the HTTP call. Used by tests.
     */
    public function __construct(
        private readonly string $measurementId,
        private readonly string $apiSecret,
        private readonly bool $euEndpoint,
        ?callable $transport = null,
    ) {
        $this->post = \Closure::fromCallable($transport ?? [AdHttp::class, 'postJson']);
    }

    public function key(): string
    {
        return 'ga4';
    }

    public function name(): string
    {
        return 'Google Analytics 4';
    }

    public function send(AdPurchase $purchase): AdSendResult
    {
        $unmet = Ga4Payload::unmet($purchase, time());
        if ($unmet !== null) {
            return AdSendResult::skipped($unmet);
        }

        try {
            [$status] = ($this->post)(
                $this->euEndpoint ? self::ENDPOINT_EU : self::ENDPOINT_GLOBAL,
                Ga4Payload::body($purchase),
                ['measurement_id' => $this->measurementId, 'api_secret' => $this->apiSecret],
            );
        } catch (RuntimeException $e) {
            return AdSendResult::retry(null, $e->getMessage());
        }

        if ($status >= 200 && $status < 300) {
            return AdSendResult::sent($status, 'accepted by Measurement Protocol');
        }

        $detail = 'HTTP ' . $status;

        return $status === 408 || $status === 429 || $status >= 500
            ? AdSendResult::retry($status, $detail)
            : AdSendResult::failed($status, $detail);
    }
}
