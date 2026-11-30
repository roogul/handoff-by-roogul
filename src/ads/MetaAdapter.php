<?php

declare(strict_types=1);

namespace roogul\handoff\ads;

use RuntimeException;
use roogul\handoff\domain\AdPurchase;
use roogul\handoff\domain\MetaPayload;

/**
 * Meta Conversions API. The access token goes in the JSON body, never in the URL.
 */
final class MetaAdapter implements AdPlatformInterface
{
    /** Pinned. Meta supports each Graph API version for at least two years. */
    public const GRAPH_VERSION = 'v26.0';

    /** Graph error codes that mean "temporary or rate limited", so retrying is sensible. */
    private const TRANSIENT_CODES = [1, 2, 4, 17, 32, 613];

    /** @var \Closure(string, array<string, mixed>, array<string, string>): array{0: int, 1: string} */
    private readonly \Closure $post;

    /**
     * @param (callable(string, array<string, mixed>, array<string, string>): array{0: int, 1: string})|null $transport Replaces the HTTP call. Used by tests.
     */
    public function __construct(
        private readonly string $pixelId,
        private readonly string $accessToken,
        private readonly ?string $testEventCode,
        ?callable $transport = null,
    ) {
        $this->post = \Closure::fromCallable($transport ?? [AdHttp::class, 'postJson']);
    }

    public function key(): string
    {
        return 'meta';
    }

    public function name(): string
    {
        return 'Meta';
    }

    public function send(AdPurchase $purchase): AdSendResult
    {
        $unmet = MetaPayload::unmet($purchase, time());
        if ($unmet !== null) {
            return AdSendResult::skipped($unmet);
        }

        $body = [
            'data' => [MetaPayload::event($purchase)],
            'access_token' => $this->accessToken,
        ];
        if ($this->testEventCode !== null && $this->testEventCode !== '') {
            $body['test_event_code'] = $this->testEventCode;
        }

        $url = 'https://graph.facebook.com/' . self::GRAPH_VERSION . '/' . rawurlencode($this->pixelId) . '/events';
        try {
            [$status, $raw] = ($this->post)($url, $body, []);
        } catch (RuntimeException $e) {
            return AdSendResult::retry(null, $e->getMessage());
        }

        $decoded = json_decode($raw, true);
        $decoded = is_array($decoded) ? $decoded : [];

        if ($status >= 200 && $status < 300) {
            $received = (int)($decoded['events_received'] ?? 0);
            if ($received < 1) {
                return AdSendResult::failed($status, 'Meta accepted the request but reported no events received.');
            }

            return AdSendResult::sent($status, 'events_received=' . $received . ($this->testEventCode ? ' (test event)' : ''));
        }

        $error = is_array($decoded['error'] ?? null) ? $decoded['error'] : [];
        $code = isset($error['code']) ? (int)$error['code'] : null;
        $detail = AdHttp::scrub(trim(
            'HTTP ' . $status
            . ($code !== null ? ' code ' . $code : '')
            . (isset($error['message']) && is_string($error['message']) ? ': ' . $error['message'] : '')
            . (isset($error['fbtrace_id']) && is_string($error['fbtrace_id']) ? ' (trace ' . $error['fbtrace_id'] . ')' : ''),
        ));

        $transient = $status === 408 || $status === 429 || $status >= 500
            || ($code !== null && in_array($code, self::TRANSIENT_CODES, true));

        return $transient ? AdSendResult::retry($status, $detail) : AdSendResult::failed($status, $detail);
    }
}
