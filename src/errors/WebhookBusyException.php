<?php

declare(strict_types=1);

namespace roogul\handoff\errors;

/**
 * Another request is processing the same Stripe event right now. The webhook answers with a
 * non-2xx status so Stripe delivers the event again later, by which time it is finished.
 */
final class WebhookBusyException extends \RuntimeException
{
}
