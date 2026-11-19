<?php

declare(strict_types=1);

namespace roogul\handoff\domain;

/**
 * Whether a download grant may be used. The counter itself is incremented atomically by the caller.
 */
final class DownloadPolicy
{
    public function decide(Entitlement $entitlement, \DateTimeImmutable $now): DownloadDecision
    {
        if (!in_array($entitlement->orderStatus, ['paid', 'partially_refunded'], true)) {
            return DownloadDecision::deny('order');
        }

        if ($entitlement->revoked) {
            return DownloadDecision::deny('revoked');
        }

        if ($entitlement->expiresAt !== null && $entitlement->expiresAt <= $now) {
            return DownloadDecision::deny('expired');
        }

        if ($entitlement->downloadCount >= $entitlement->downloadLimit) {
            return DownloadDecision::deny('limit');
        }

        return DownloadDecision::allow();
    }
}
