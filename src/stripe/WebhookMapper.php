<?php

declare(strict_types=1);

namespace roogul\handoff\stripe;

use Stripe\Event;

/**
 * Maps a verified Stripe event onto the small set of actions this plugin handles.
 */
final class WebhookMapper
{
    public function map(Event $event): MappedWebhook
    {
        $object = $event->data->object ?? null;

        return match ($event->type) {
            'checkout.session.completed', 'checkout.session.async_payment_succeeded' => new MappedWebhook(
                MappedWebhook::FULFIL,
                $event->id,
                $event->type,
                sessionId: isset($object->id) ? (string)$object->id : null,
            ),
            'checkout.session.async_payment_failed' => new MappedWebhook(
                MappedWebhook::LOG,
                $event->id,
                $event->type,
                sessionId: isset($object->id) ? (string)$object->id : null,
            ),
            'checkout.session.expired' => new MappedWebhook(
                MappedWebhook::ABANDONED,
                $event->id,
                $event->type,
                sessionId: isset($object->id) ? (string)$object->id : null,
            ),
            'charge.refunded' => new MappedWebhook(
                MappedWebhook::REFUND,
                $event->id,
                $event->type,
                paymentIntentId: self::id($object->payment_intent ?? null),
                amount: isset($object->amount) ? (int)$object->amount : null,
                amountRefunded: isset($object->amount_refunded) ? (int)$object->amount_refunded : null,
            ),
            'charge.dispute.created' => new MappedWebhook(
                MappedWebhook::DISPUTE,
                $event->id,
                $event->type,
                paymentIntentId: self::id($object->payment_intent ?? null),
            ),
            default => new MappedWebhook(MappedWebhook::IGNORE, $event->id, $event->type),
        };
    }

    private static function id(mixed $value): ?string
    {
        if (is_string($value) && $value !== '') {
            return $value;
        }
        if (is_object($value) && isset($value->id)) {
            return (string)$value->id;
        }

        return null;
    }
}
