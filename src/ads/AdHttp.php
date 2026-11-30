<?php

declare(strict_types=1);

namespace roogul\handoff\ads;

use Craft;
use GuzzleHttp\Exception\GuzzleException;
use RuntimeException;

/**
 * JSON POSTs to ad platforms. Secrets can sit in the URL (GA4 `api_secret`), and Guzzle puts the
 * full URL in its exception messages, so anything that might be logged goes through scrub().
 */
final class AdHttp
{
    private const MAX_DETAIL = 255;

    /**
     * @param array<string, mixed> $json
     * @param array<string, string> $query
     * @return array{0: int, 1: string} HTTP status and raw body.
     * @throws RuntimeException On a transport failure. The message is already scrubbed.
     */
    public static function postJson(string $url, array $json, array $query = []): array
    {
        $options = [
            'json' => $json,
            'headers' => ['Accept' => 'application/json'],
            'http_errors' => false,
            'timeout' => 10,
            'connect_timeout' => 5,
        ];
        if ($query !== []) {
            $options['query'] = $query;
        }

        try {
            $response = Craft::createGuzzleClient()->request('POST', $url, $options);
        } catch (GuzzleException $e) {
            // Deliberately not chained: the previous exception carries the unscrubbed URL.
            throw new RuntimeException(self::scrub('Request failed: ' . $e->getMessage()));
        }

        return [$response->getStatusCode(), (string)$response->getBody()];
    }

    /** Removes secrets from text that may be logged or stored, and caps its length. */
    public static function scrub(string $text): string
    {
        $text = (string)preg_replace('/((?:api_secret|access_token)=)[^&\s"\']+/i', '$1***', $text);
        $text = (string)preg_replace('/("(?:api_secret|access_token)"\s*:\s*")[^"]*/i', '$1***', $text);

        return mb_strimwidth($text, 0, self::MAX_DETAIL, '…', 'UTF-8');
    }
}
