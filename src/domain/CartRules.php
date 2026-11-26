<?php

declare(strict_types=1);

namespace roogul\handoff\domain;

/**
 * Pure cart rules. No Craft calls, so they can be unit tested.
 *
 * Digital products are one per buyer, so a cart is an ordered, de-duplicated list of entry IDs.
 */
final class CartRules
{
    /**
     * Upper bound on items. Keeps Checkout line items small and the `craftEntryIds`
     * metadata comfortably under Stripe's 500-character value limit.
     */
    public const MAX_ITEMS = 20;

    /** How many pending checkouts to remember per browser before the oldest are dropped. */
    public const MAX_PENDING_CHECKOUTS = 10;

    /**
     * @param array<mixed> $ids
     * @return list<int>
     */
    public static function normalise(array $ids, int $max = self::MAX_ITEMS): array
    {
        $out = [];
        foreach ($ids as $id) {
            if (!is_int($id) && !(is_string($id) && ctype_digit($id))) {
                continue;
            }
            $id = (int)$id;
            if ($id > 0 && !in_array($id, $out, true)) {
                $out[] = $id;
            }
            if (count($out) >= $max) {
                break;
            }
        }

        return $out;
    }

    /**
     * @param list<int> $cart
     * @return array{ids: list<int>, status: 'added'|'present'|'full'|'invalid'}
     */
    public static function add(array $cart, int $entryId, int $max = self::MAX_ITEMS): array
    {
        $cart = self::normalise($cart, $max);
        if ($entryId < 1) {
            return ['ids' => $cart, 'status' => 'invalid'];
        }
        if (in_array($entryId, $cart, true)) {
            return ['ids' => $cart, 'status' => 'present'];
        }
        if (count($cart) >= $max) {
            return ['ids' => $cart, 'status' => 'full'];
        }
        $cart[] = $entryId;

        return ['ids' => $cart, 'status' => 'added'];
    }

    /**
     * @param list<int> $cart
     * @param list<int> $remove
     * @return list<int>
     */
    public static function withoutIds(array $cart, array $remove): array
    {
        return array_values(array_diff($cart, $remove));
    }

    /**
     * Splits the cart into items that are still purchasable and items that are not.
     *
     * @param list<int> $cart
     * @param list<int> $purchasable
     * @return array{kept: list<int>, dropped: list<int>}
     */
    public static function partition(array $cart, array $purchasable): array
    {
        $ok = array_fill_keys($purchasable, true);
        $kept = [];
        $dropped = [];
        foreach ($cart as $id) {
            if (isset($ok[$id])) {
                $kept[] = $id;
            } else {
                $dropped[] = $id;
            }
        }

        return ['kept' => $kept, 'dropped' => $dropped];
    }

    /**
     * Upsells offered for a cart: the union of each item's upsells, de-duplicated, and never
     * an item that is already in the cart.
     *
     * @param list<list<int>> $upsellIdsPerItem
     * @param list<int> $cartIds
     * @return list<int>
     */
    public static function mergeUpsells(array $upsellIdsPerItem, array $cartIds): array
    {
        $exclude = array_fill_keys($cartIds, true);
        $out = [];
        foreach ($upsellIdsPerItem as $ids) {
            foreach ($ids as $id) {
                $id = (int)$id;
                if ($id > 0 && !isset($exclude[$id]) && !in_array($id, $out, true)) {
                    $out[] = $id;
                }
            }
        }

        return $out;
    }

    /**
     * Records which entries a Stripe Checkout Session contains, so they can be removed from the
     * cart once the buyer reaches the thanks page. Oldest entries are dropped beyond the cap.
     *
     * @param array<string, list<int>> $pending
     * @param list<int> $entryIds
     * @return array<string, list<int>>
     */
    public static function rememberCheckout(array $pending, string $sessionId, array $entryIds, int $max = self::MAX_PENDING_CHECKOUTS): array
    {
        unset($pending[$sessionId]);
        $pending[$sessionId] = array_values($entryIds);
        while (count($pending) > $max) {
            array_shift($pending);
        }

        return $pending;
    }
}
