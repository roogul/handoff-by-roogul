<?php

declare(strict_types=1);

namespace roogul\handoff\domain;

use Craft;
use Throwable;

/**
 * Encrypts bearer tokens at rest so resend can reuse links without rotation.
 */
final class Secret
{
    public static function seal(string $plain): string
    {
        return Craft::$app->getSecurity()->encryptByKey($plain);
    }

    public static function open(?string $cipher): ?string
    {
        if ($cipher === null || $cipher === '') {
            return null;
        }
        try {
            $plain = Craft::$app->getSecurity()->decryptByKey($cipher);
        } catch (Throwable) {
            return null;
        }

        return is_string($plain) && $plain !== '' ? $plain : null;
    }
}
