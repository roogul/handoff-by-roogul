<?php

declare(strict_types=1);

namespace roogul\handoff\stripe;

use Stripe\ApiRequestor;
use Stripe\HttpClient\CurlClient;
use Stripe\StripeClient;

final class StripeClientFactory
{
    /**
     * Network retries for 429, 409, 5xx and connection errors. stripe-php only adds its own
     * Idempotency-Key when the global retry setting is on, so every create call passes
     * idempotent() to keep a retried create from running twice.
     */
    public const MAX_NETWORK_RETRIES = 2;

    /** Bounded so a slow Stripe API cannot pin PHP workers for stripe-php's 80 s default. */
    public const TIMEOUT_SECONDS = 20;
    public const CONNECT_TIMEOUT_SECONDS = 5;

    private static bool $httpConfigured = false;

    public function make(string $secretKey): StripeClient
    {
        self::configureHttpClient();

        return new StripeClient([
            'api_key' => $secretKey,
            'max_network_retries' => self::MAX_NETWORK_RETRIES,
        ]);
    }

    /**
     * Request options for a create call. stripe-php reuses the same headers for each of its
     * internal retries, so a create that Stripe accepted but whose response was lost is not
     * repeated. Use a fresh key per logical call.
     *
     * @return array{idempotency_key: string}
     */
    public static function idempotent(): array
    {
        return ['idempotency_key' => 'handoff-' . bin2hex(random_bytes(16))];
    }

    /**
     * stripe-php shares one HTTP client per process, so this applies to every Stripe call in the
     * process that has not set its own timeouts, another plugin's included. They are tightened
     * only while still at the library defaults, so a site or plugin that set its own keeps them.
     */
    private static function configureHttpClient(): void
    {
        if (self::$httpConfigured) {
            return;
        }
        self::$httpConfigured = true;

        $client = ApiRequestor::httpClient();
        if (
            $client instanceof CurlClient
            && $client->getTimeout() === CurlClient::DEFAULT_TIMEOUT
            && $client->getConnectTimeout() === CurlClient::DEFAULT_CONNECT_TIMEOUT
        ) {
            $client->setTimeout(self::TIMEOUT_SECONDS);
            $client->setConnectTimeout(self::CONNECT_TIMEOUT_SECONDS);
        }
    }
}
