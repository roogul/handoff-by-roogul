<?php

declare(strict_types=1);

namespace roogul\handoff\domain;

/**
 * The resend endpoint always returns this copy, whether or not the address has orders.
 */
final class ResendResponse
{
    public const MESSAGE = 'If an order matches those details, we’ve sent the order email again. It can take a few minutes to arrive, so check your spam folder too. Download counts and expiry dates stay the same.';
}
