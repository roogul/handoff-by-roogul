<?php

declare(strict_types=1);

namespace roogul\handoff\stripe;

final class DashboardLinks
{
    public static function product(?string $id, string $mode): ?string
    {
        return self::path($id, $mode, 'products');
    }

    public static function payment(?string $id, string $mode): ?string
    {
        return self::path($id, $mode, 'payments');
    }

    private static function path(?string $id, string $mode, string $section): ?string
    {
        if ($id === null || $id === '') {
            return null;
        }

        $base = $mode === 'live'
            ? 'https://dashboard.stripe.com'
            : 'https://dashboard.stripe.com/test';

        return $base . '/' . $section . '/' . rawurlencode($id);
    }
}
