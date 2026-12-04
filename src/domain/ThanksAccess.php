<?php

declare(strict_types=1);

namespace roogul\handoff\domain;

/**
 * Decides whether a thanks-page visit may see an order's details and download links.
 *
 * The Stripe session ID in the success URL ends up in browser history, server and CDN logs,
 * analytics and screenshots, so on its own it is not proof of ownership. A visit qualifies
 * when the browser that started the checkout returns within a day, or when the order is
 * still fresh (the buyer may finish payment in a different browser or an in-app webview).
 * Everyone else is sent to the emailed links.
 *
 * The browser's claim is kept in a signed cookie (Cart::claimThanks()), not the PHP session,
 * so it lasts the full day even when the session expires sooner.
 */
final class ThanksAccess
{
    /** How long a fresh order can be opened from any browser that holds its session ID. */
    public const FRESH_ORDER_SECONDS = 3600;

    /** How long the browser that started the checkout keeps access to its thanks page. */
    public const BROWSER_SECONDS = 86400;

    /** Upper bound on remembered thanks visits per browser. */
    public const MAX_REMEMBERED = 10;

    /** Shortest life of a download gate, so a visit just before access ends can still download. */
    public const MIN_GATE_SECONDS = 300;

    /** Review reason for orders that were delivered but had unmatched Stripe lines. */
    public const DELIVERED_REVIEW_REASON = 'line_mismatch';

    private const SESSION_ID_PATTERN = '/^cs_(?:test|live)_[A-Za-z0-9_]{1,240}$/D';

    /** Stripe Checkout Session IDs look like cs_test_… or cs_live_…, letters, digits and underscores. */
    public static function isCheckoutSessionId(string $value): bool
    {
        return (bool)preg_match(self::SESSION_ID_PATTERN, $value);
    }

    /**
     * @param int|null $browserClaimedAt When this browser first proved it started the checkout, or null
     * @param int|null $orderCreatedAt Unix time the order was created, or null when there is no order yet
     */
    public static function allows(?int $browserClaimedAt, ?int $orderCreatedAt, int $now): bool
    {
        if ($browserClaimedAt !== null && $now - $browserClaimedAt <= self::BROWSER_SECONDS) {
            return true;
        }

        return $orderCreatedAt !== null && $now - $orderCreatedAt <= self::FRESH_ORDER_SECONDS;
    }

    /**
     * What a thanks-page visit (or a status poll) may see.
     *
     * - `pending`: no order yet (the webhook hasn't arrived).
     * - `missing`: an order exists, but this visitor can't show it is theirs.
     * - `review`: held for review, no links on the page.
     * - `ready`: show the order and its download links. Orders delivered with unmatched
     *   Stripe lines are ready too, because their links have already been emailed.
     *
     * `gateTtl` is how long the download gate may live, never past the end of this visitor's
     * access (plus MIN_GATE_SECONDS), and 0 when no gate may be issued.
     *
     * @return array{state: 'pending'|'missing'|'review'|'ready', gateTtl: int}
     */
    public static function view(
        bool $orderExists,
        ?int $browserClaimedAt,
        ?int $orderCreatedAt,
        bool $needsReview,
        ?string $reviewReason,
        int $now,
    ): array {
        if (!$orderExists) {
            return ['state' => 'pending', 'gateTtl' => 0];
        }
        if (!self::allows($browserClaimedAt, $orderCreatedAt, $now)) {
            return ['state' => 'missing', 'gateTtl' => 0];
        }
        if ($needsReview && $reviewReason !== self::DELIVERED_REVIEW_REASON) {
            return ['state' => 'review', 'gateTtl' => 0];
        }

        return ['state' => 'ready', 'gateTtl' => self::gateTtl($browserClaimedAt, $orderCreatedAt, $now)];
    }

    /** Seconds a download gate may live for this visitor, at most ThanksGate::TTL_SECONDS. */
    public static function gateTtl(?int $browserClaimedAt, ?int $orderCreatedAt, int $now): int
    {
        $ends = 0;
        if ($browserClaimedAt !== null) {
            $ends = max($ends, $browserClaimedAt + self::BROWSER_SECONDS);
        }
        if ($orderCreatedAt !== null) {
            $ends = max($ends, $orderCreatedAt + self::FRESH_ORDER_SECONDS);
        }

        return max(self::MIN_GATE_SECONDS, min(ThanksGate::TTL_SECONDS, $ends - $now));
    }

    /**
     * Valid, unexpired claims from a stored value (a cookie may hold anything).
     *
     * @return array<string, int>
     */
    public static function claims(mixed $stored, int $now): array
    {
        $clean = [];
        if (!is_array($stored)) {
            return $clean;
        }
        foreach ($stored as $id => $at) {
            if (is_string($id) && self::isCheckoutSessionId($id) && is_int($at) && $at <= $now && $now - $at <= self::BROWSER_SECONDS) {
                $clean[$id] = $at;
            }
        }

        return $clean;
    }

    /**
     * Records a claim and keeps only the newest unexpired entries.
     *
     * @param array<mixed> $claims session ID => unix time
     * @return array<string, int>
     */
    public static function remember(array $claims, string $sessionId, int $now): array
    {
        $clean = [];
        foreach ($claims as $id => $at) {
            if (is_string($id) && is_int($at) && $now - $at <= self::BROWSER_SECONDS) {
                $clean[$id] = $at;
            }
        }
        unset($clean[$sessionId]);
        $clean[$sessionId] = $now;
        while (count($clean) > self::MAX_REMEMBERED) {
            array_shift($clean);
        }

        return $clean;
    }
}
