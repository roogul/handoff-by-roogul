<?php

declare(strict_types=1);

namespace roogul\handoff\domain;

use Craft;
use Throwable;
use yii\base\Security;

/**
 * Encrypts bearer tokens at rest so resend can reuse links without rotation.
 *
 * Ciphertext is base64-encoded so it stores safely in utf8mb4 text columns under
 * MySQL strict mode.
 */
final class Secret
{
    public static function seal(string $plain, ?string $key = null): string
    {
        $raw = $key !== null
            ? (new Security())->encryptByKey($plain, $key)
            : Craft::$app->getSecurity()->encryptByKey($plain);

        return base64_encode($raw);
    }

    public static function open(?string $cipher, ?string $key = null): ?string
    {
        if ($cipher === null || $cipher === '') {
            return null;
        }

        $raw = base64_decode($cipher, true);
        if ($raw === false) {
            return null;
        }

        try {
            $plain = $key !== null
                ? (new Security())->decryptByKey($raw, $key)
                : Craft::$app->getSecurity()->decryptByKey($raw);
        } catch (Throwable) {
            return null;
        }

        return is_string($plain) && $plain !== '' ? $plain : null;
    }
}
