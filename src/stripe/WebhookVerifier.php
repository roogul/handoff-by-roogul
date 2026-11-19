<?php

declare(strict_types=1);

namespace roogul\handoff\stripe;

use Stripe\Event;
use Stripe\Webhook;

final class WebhookVerifier
{
    public function construct(string $payload, string $signature, string $secret): Event
    {
        return Webhook::constructEvent($payload, $signature, $secret);
    }
}
