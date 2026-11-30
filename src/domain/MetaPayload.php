<?php

declare(strict_types=1);

namespace roogul\handoff\domain;

/**
 * One Meta Conversions API `Purchase` event.
 *
 * `event_id` is the order reference. The browser Pixel must send the same value as `eventID` so
 * Meta counts the purchase once. `data_processing_options` is sent empty on purpose: it states
 * that Limited Data Use is not applied.
 */
final class MetaPayload
{
    /** Meta rejects the whole request when an event is older than 7 days. Stay an hour inside that. */
    public const MAX_AGE_SECONDS = 601200;

    /**
     * Why the event can't be sent, or null when it can. The reasons are stored in the audit log.
     */
    public static function unmet(AdPurchase $purchase, int $now): ?string
    {
        if (AdHash::emailForMeta($purchase->email) === null) {
            return 'no_email';
        }
        // Meta requires a user agent for website events.
        if ($purchase->tracking->userAgent === null) {
            return 'no_client_user_agent';
        }
        if ($now - $purchase->occurredAt > self::MAX_AGE_SECONDS) {
            return 'event_too_old';
        }

        return null;
    }

    /** @return array<string, mixed> */
    public static function event(AdPurchase $purchase): array
    {
        $tracking = $purchase->tracking;
        $currency = strtoupper($purchase->currency);

        $userData = array_filter([
            'em' => [AdHash::emailForMeta($purchase->email)],
            'client_ip_address' => $tracking->ip,
            'client_user_agent' => $tracking->userAgent,
            'fbp' => $tracking->fbp,
            'fbc' => $tracking->fbc,
        ], static fn(mixed $value): bool => $value !== null);

        $contents = [];
        $contentIds = [];
        foreach ($purchase->items as $item) {
            if ($item['id'] === null) {
                continue;
            }
            $contentIds[] = $item['id'];
            $contents[] = [
                'id' => $item['id'],
                'quantity' => 1,
                'item_price' => Money::toMajor($item['amount'], $currency),
            ];
        }

        $customData = [
            'currency' => $currency,
            'value' => Money::toMajor($purchase->amountTotal, $currency),
            'order_id' => $purchase->reference,
            'num_items' => count($purchase->items),
            'content_type' => 'product',
        ];
        if ($contentIds !== []) {
            $customData['content_ids'] = $contentIds;
            $customData['contents'] = $contents;
        }

        return [
            'event_name' => 'Purchase',
            'event_time' => $purchase->occurredAt,
            'event_id' => $purchase->reference,
            'action_source' => 'website',
            'event_source_url' => $purchase->sourceUrl,
            'user_data' => $userData,
            'custom_data' => $customData,
            'data_processing_options' => [],
        ];
    }
}
