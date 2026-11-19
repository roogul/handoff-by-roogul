<?php

declare(strict_types=1);

namespace roogul\handoff\stripe;

use Stripe\StripeClient;

final class SessionReader
{
    public function __construct(private readonly StripeClient $client)
    {
    }

    public function retrieve(string $sessionId): CheckoutSessionData
    {
        $session = $this->client->checkout->sessions->retrieve($sessionId, [
            'expand' => ['line_items', 'payment_intent'],
        ]);

        return CheckoutSessionData::fromStripeObject($session);
    }
}
