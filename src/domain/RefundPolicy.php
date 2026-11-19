<?php

declare(strict_types=1);

namespace roogul\handoff\domain;

/**
 * Full refunds always revoke downloads. Partial refunds follow the plugin setting.
 */
final class RefundPolicy
{
    public function decide(int $amount, int $amountRefunded, string $partialBehavior): RefundDecision
    {
        $full = $amount > 0 && $amountRefunded >= $amount;
        if ($full) {
            return new RefundDecision('refunded', true);
        }

        return new RefundDecision('partially_refunded', $partialBehavior === 'revoke');
    }
}
