<?php

declare(strict_types=1);

namespace roogul\handoff\stripe;

use Stripe\StripeClient;

final class StripeClientFactory
{
    public function make(string $secretKey): StripeClient
    {
        return new StripeClient($secretKey);
    }
}
