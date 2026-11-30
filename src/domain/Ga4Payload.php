<?php

declare(strict_types=1);

namespace roogul\handoff\domain;

/**
 * One GA4 Measurement Protocol `purchase` event.
 *
 * GA4 de-duplicates purchases on `transaction_id`, so the browser event must use the order
 * reference too. Attribution to a Google Ads click depends on `client_id` and `session_id`
 * joining the buyer's original session. Measurement Protocol has no `gclid` field.
 *
 * The consent block is only ever built for buyers who granted marketing consent, so both
 * signals are GRANTED. Buyers who declined never reach this class.
 */
final class Ga4Payload
{
    /** Measurement Protocol ignores events older than 72 hours. Stay an hour inside that. */
    public const MAX_AGE_SECONDS = 255600;

    public static function unmet(AdPurchase $purchase, int $now): ?string
    {
        if ($purchase->tracking->gaClientId === null) {
            return 'no_ga_client_id';
        }
        if ($now - $purchase->occurredAt > self::MAX_AGE_SECONDS) {
            return 'event_too_old';
        }

        return null;
    }

    /** @return array<string, mixed> */
    public static function body(AdPurchase $purchase): array
    {
        $tracking = $purchase->tracking;
        $currency = strtoupper($purchase->currency);

        $items = [];
        foreach ($purchase->items as $item) {
            $row = [
                'item_name' => $item['name'],
                'price' => Money::toMajor($item['amount'], $currency),
                'quantity' => 1,
            ];
            if ($item['id'] !== null) {
                $row['item_id'] = $item['id'];
            }
            $items[] = $row;
        }

        $params = [
            'transaction_id' => $purchase->reference,
            'currency' => $currency,
            'value' => Money::toMajor($purchase->amountTotal, $currency),
            'tax' => Money::toMajor($purchase->amountTax, $currency),
            'items' => $items,
            'engagement_time_msec' => 1,
        ];
        if ($tracking->gaSessionId !== null) {
            $params['session_id'] = (int)$tracking->gaSessionId;
        }

        $body = [
            'client_id' => (string)$tracking->gaClientId,
            'timestamp_micros' => $purchase->occurredAt * 1000000,
            'consent' => [
                'ad_user_data' => 'GRANTED',
                'ad_personalization' => 'GRANTED',
            ],
            'events' => [['name' => 'purchase', 'params' => $params]],
        ];

        $email = AdHash::emailForGoogle($purchase->email);
        if ($email !== null) {
            $body['user_data'] = ['sha256_email_address' => [$email]];
        }
        if ($tracking->ip !== null) {
            // Without this GA4 would place every conversion at the server's location.
            $body['ip_override'] = $tracking->ip;
        }

        return $body;
    }
}
