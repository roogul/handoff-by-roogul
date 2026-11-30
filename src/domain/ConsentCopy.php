<?php

declare(strict_types=1);

namespace roogul\handoff\domain;

final class ConsentCopy
{
    public const DEFAULT_TEXT = 'I agree to the [Terms] and request immediate access to my download. I understand I lose my 14-day right to cancel once the download is made available.';

    /**
     * Placeholder for sessions and meetings. It deliberately does not claim immediate access or a
     * lost cancellation right. Replace it with wording reviewed for your own session terms.
     */
    public const SESSION_TEXT = 'I agree to the [Terms] for booked sessions.';

    /** Stored on orders and in Stripe metadata for session-only checkouts (there is no numbered version). */
    public const SESSION_VERSION = 'session';

    /** Stored on orders and in Stripe metadata for checkouts containing both downloads and sessions. */
    public const MIXED_VERSION = 'mixed';

    /**
     * Combines the download waiver and session terms for a mixed checkout.
     */
    public static function combine(string $downloadText, string $sessionText): string
    {
        $download = trim($downloadText);
        $session = trim($sessionText);
        if ($download === '') {
            return $session;
        }
        if ($session === '' || $session === $download) {
            return $download;
        }

        return $download . ' ' . $session;
    }
}
