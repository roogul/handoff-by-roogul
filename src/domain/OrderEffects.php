<?php

declare(strict_types=1);

namespace roogul\handoff\domain;

/**
 * The follow-up work a new order still owes: the delivery email, an admin alert, the CRM sync
 * and ad conversions.
 *
 * The list is stored on the order (shop_orders.pendingEffects) in the same transaction that
 * creates it, and each item is removed once it has been queued. If queueing fails after the
 * order has committed, the webhook fails, Stripe retries it, and the retry queues only what is
 * still owed. Without this, the retry would find the order and do nothing, and the buyer
 * would never get their links.
 *
 * Items are queued at least once: a crash between queueing one and clearing it repeats it on
 * the next retry. The exception is CRM_EVENT, which is cleared first and so runs at most once.
 */
final class OrderEffects
{
    public const EMAIL = 'email';
    /** Crm::EVENT_AFTER_FULFIL. Cleared before it runs, so listeners run at most once. */
    public const CRM_EVENT = 'crm_event';
    public const CRM = 'crm';
    public const ADS = 'ads';
    public const LINE_MISMATCH = 'line_mismatch';

    private const ALERT_PREFIX = 'alert:';
    private const ALERT_PATTERN = '/^alert:([a-z0-9_]{1,64})(?::(\d{1,6}):(\d{1,6}))?$/';

    /**
     * What a newly created order owes, in the order it's queued.
     *
     * @param string|null $alert Review reason to alert an admin about, or null
     * @return list<string>
     */
    public static function owed(bool $deliver, ?string $alert, int $purchased = 0, int $matched = 0): array
    {
        $effects = [];
        if ($deliver) {
            $effects[] = self::EMAIL;
        }
        if ($alert === self::LINE_MISMATCH) {
            $effects[] = self::ALERT_PREFIX . self::LINE_MISMATCH . ':' . max(0, $purchased) . ':' . max(0, $matched);
        } elseif ($alert !== null) {
            $reason = strtolower((string)preg_replace('/[^A-Za-z0-9_]/', '_', $alert));
            $effects[] = self::ALERT_PREFIX . (substr($reason, 0, 64) ?: 'review');
        }
        $effects[] = self::CRM_EVENT;
        $effects[] = self::CRM;
        $effects[] = self::ADS;

        return $effects;
    }

    /**
     * The alert an effect describes, or null when it isn't an alert.
     *
     * @return array{reason: string, purchased: int, matched: int}|null
     */
    public static function alert(string $effect): ?array
    {
        if (!preg_match(self::ALERT_PATTERN, $effect, $m)) {
            return null;
        }

        return [
            'reason' => $m[1],
            'purchased' => isset($m[2]) ? (int)$m[2] : 0,
            'matched' => isset($m[3]) ? (int)$m[3] : 0,
        ];
    }

    /**
     * Whether a replayed item no longer applies because of what happened to the order since it
     * was created. Alerts always go out.
     *
     * @param bool $linksIssued The order's links were already issued (a resend, or an earlier
     *     delivery job that ran), so a delivery email would only rotate them
     * @param bool $withdrawn The order was refunded in full or disputed
     * @param bool $accessRevoked Every download was revoked (a partial refund under the
     *     "revoke" setting, or a CP revoke) and there's no session to tell the buyer about, so
     *     a delivery email would only carry dead links
     */
    public static function obsolete(string $effect, bool $linksIssued, bool $withdrawn, bool $accessRevoked = false): bool
    {
        if (self::alert($effect) !== null) {
            return false;
        }
        if ($withdrawn) {
            return true;
        }

        return $effect === self::EMAIL && ($linksIssued || $accessRevoked);
    }

    /** Column value for a list of effects. Null when nothing is owed. */
    public static function encode(array $effects): ?string
    {
        $effects = self::clean($effects);

        return $effects === [] ? null : json_encode($effects, JSON_UNESCAPED_SLASHES);
    }

    /**
     * Effects stored on an order. Anything unrecognised is ignored.
     *
     * @return list<string>
     */
    public static function decode(mixed $stored): array
    {
        if (!is_string($stored) || $stored === '') {
            return [];
        }
        $decoded = json_decode($stored, true);

        return is_array($decoded) ? self::clean($decoded) : [];
    }

    /**
     * @param list<string> $effects
     * @return list<string>
     */
    public static function without(array $effects, string $done): array
    {
        return array_values(array_filter($effects, static fn($effect) => $effect !== $done));
    }

    /** @return list<string> */
    private static function clean(array $effects): array
    {
        $out = [];
        foreach ($effects as $effect) {
            if (!is_string($effect)) {
                continue;
            }
            if (in_array($effect, [self::EMAIL, self::CRM_EVENT, self::CRM, self::ADS], true) || self::alert($effect) !== null) {
                $out[] = $effect;
            }
        }

        return array_values(array_unique($out));
    }
}
