<?php

declare(strict_types=1);

namespace roogul\handoff\stripe;

final class MappedWebhook
{
    public const FULFIL = 'fulfil';
    public const LOG = 'log';
    public const REFUND = 'refund';
    public const DISPUTE = 'dispute';
    public const ABANDONED = 'abandoned';
    public const IGNORE = 'ignore';

    public function __construct(
        public readonly string $action,
        public readonly string $eventId,
        public readonly string $type,
        public readonly ?string $sessionId = null,
        public readonly ?string $paymentIntentId = null,
        public readonly ?int $amount = null,
        public readonly ?int $amountRefunded = null,
    ) {
    }
}
