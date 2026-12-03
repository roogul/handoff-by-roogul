<?php

declare(strict_types=1);

namespace roogul\handoff\domain;

/**
 * Pure cart discount / bundle matching rules.
 *
 * Evaluates a basket against configured rules and picks the single rule that gives
 * the buyer the highest saving (Stripe Checkout accepts one coupon per session).
 */
final class DiscountRules
{
    public const TYPE_PERCENT = 'percent';
    public const TYPE_FIXED = 'fixed';

    /**
     * @param list<array{entryId: int, amount: int, currency: string}> $items
     * @param list<array{
     *     id: int,
     *     name: string,
     *     enabled: bool,
     *     requiredQuantity: int,
     *     discountType: string,
     *     percentOff: ?float,
     *     amountOff: ?int,
     *     currency: string,
     *     appliesToAll: bool,
     *     eligibleEntryIds: list<int>,
     *     stripeCouponId: ?string,
     * }> $rules
     */
    public static function bestMatch(array $items, array $rules): ?DiscountMatch
    {
        if ($items === [] || $rules === []) {
            return null;
        }

        $currency = strtolower((string)($items[0]['currency'] ?? ''));
        if ($currency === '') {
            return null;
        }

        $subtotal = 0;
        foreach ($items as $item) {
            if (strtolower((string)$item['currency']) !== $currency) {
                return null;
            }
            $subtotal += max(0, (int)$item['amount']);
        }

        if ($subtotal <= 0) {
            return null;
        }

        $best = null;
        foreach ($rules as $rule) {
            $match = self::evaluate($items, $subtotal, $currency, $rule);
            if ($match === null) {
                continue;
            }
            if ($best === null || $match->saving > $best->saving || ($match->saving === $best->saving && $match->discountId < $best->discountId)) {
                $best = $match;
            }
        }

        return $best;
    }

    /**
     * @param list<array{entryId: int, amount: int, currency: string}> $items
     * @param array{
     *     id: int,
     *     name: string,
     *     enabled: bool,
     *     requiredQuantity: int,
     *     discountType: string,
     *     percentOff: ?float,
     *     amountOff: ?int,
     *     currency: string,
     *     appliesToAll: bool,
     *     eligibleEntryIds: list<int>,
     *     stripeCouponId: ?string,
     * } $rule
     */
    private static function evaluate(array $items, int $subtotal, string $currency, array $rule): ?DiscountMatch
    {
        if (!$rule['enabled']) {
            return null;
        }

        $required = max(1, (int)$rule['requiredQuantity']);
        $eligibleIds = array_values(array_unique(array_map('intval', $rule['eligibleEntryIds'])));

        $eligibleCount = 0;
        $eligibleSubtotal = 0;
        foreach ($items as $item) {
            $isEligible = $eligibleIds === [] || in_array((int)$item['entryId'], $eligibleIds, true);
            if ($isEligible) {
                $eligibleCount++;
                $eligibleSubtotal += max(0, (int)$item['amount']);
            }
        }

        if ($eligibleCount < $required) {
            return null;
        }

        $base = $rule['appliesToAll'] ? $subtotal : $eligibleSubtotal;
        if ($base <= 0) {
            return null;
        }

        $saving = 0;
        if ($rule['discountType'] === self::TYPE_PERCENT) {
            $percent = (float)($rule['percentOff'] ?? 0);
            if ($percent <= 0 || $percent > 100) {
                return null;
            }
            $saving = (int)round($base * ($percent / 100));
        } elseif ($rule['discountType'] === self::TYPE_FIXED) {
            if (strtolower((string)$rule['currency']) !== $currency) {
                return null;
            }
            $amountOff = (int)($rule['amountOff'] ?? 0);
            if ($amountOff <= 0) {
                return null;
            }
            $saving = $amountOff;
        } else {
            return null;
        }

        $saving = min($saving, $base);
        if ($saving <= 0) {
            return null;
        }

        $discountedItems = [];
        foreach ($items as $item) {
            $isEligible = $eligibleIds === [] || in_array((int)$item['entryId'], $eligibleIds, true);
            if ($rule['appliesToAll'] || $isEligible) {
                $discountedItems[] = $item;
            }
        }

        $lineSavings = self::allocateLineSavings($discountedItems, $base, $saving);

        return new DiscountMatch(
            discountId: (int)$rule['id'],
            name: (string)$rule['name'],
            saving: $saving,
            subtotal: $subtotal,
            total: max(0, $subtotal - $saving),
            currency: $currency,
            stripeCouponId: $rule['stripeCouponId'] !== '' ? $rule['stripeCouponId'] : null,
            appliesToAll: (bool)$rule['appliesToAll'],
            eligibleCount: $eligibleCount,
            lineSavings: $lineSavings,
        );
    }

    /**
     * Distributes the total saving proportionally across the discounted items so the per-line
     * savings sum exactly to $totalSaving.
     *
     * @param list<array{entryId: int, amount: int, currency: string}> $discountedItems
     * @return array<int, int>
     */
    private static function allocateLineSavings(array $discountedItems, int $base, int $totalSaving): array
    {
        if ($discountedItems === [] || $base <= 0 || $totalSaving <= 0) {
            return [];
        }

        $allocations = [];
        $remaining = $totalSaving;
        $lastIndex = count($discountedItems) - 1;

        foreach ($discountedItems as $index => $item) {
            $entryId = (int)$item['entryId'];
            $amount = max(0, (int)$item['amount']);
            if ($index === $lastIndex) {
                $share = min($amount, max(0, $remaining));
            } else {
                $share = min($amount, (int)round($totalSaving * ($amount / $base)));
                $remaining -= $share;
            }
            if ($share > 0) {
                $allocations[$entryId] = $share;
            }
        }

        return $allocations;
    }
}
