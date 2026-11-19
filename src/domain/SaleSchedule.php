<?php

declare(strict_types=1);

namespace roogul\handoff\domain;

use DateTimeImmutable;
use DateTimeInterface;

/**
 * Pure rules for whether a catalogue product is currently on sale.
 */
final class SaleSchedule
{
    public static function isOnSale(
        ?int $cataloguePrice,
        ?int $salePrice,
        bool $enabled,
        ?DateTimeInterface $startsAt,
        ?DateTimeInterface $endsAt,
        ?DateTimeInterface $now = null,
    ): bool {
        if (!$enabled || $salePrice === null || $salePrice < 1) {
            return false;
        }
        if ($cataloguePrice === null || $cataloguePrice < 1 || $salePrice >= $cataloguePrice) {
            return false;
        }

        $now = $now instanceof DateTimeInterface
            ? DateTimeImmutable::createFromInterface($now)
            : new DateTimeImmutable('now');

        if ($startsAt !== null && $now < DateTimeImmutable::createFromInterface($startsAt)) {
            return false;
        }
        if ($endsAt !== null && $now >= DateTimeImmutable::createFromInterface($endsAt)) {
            return false;
        }

        return true;
    }

    public static function effectivePrice(
        ?int $cataloguePrice,
        ?int $salePrice,
        bool $enabled,
        ?DateTimeInterface $startsAt,
        ?DateTimeInterface $endsAt,
        ?DateTimeInterface $now = null,
    ): ?int {
        if (self::isOnSale($cataloguePrice, $salePrice, $enabled, $startsAt, $endsAt, $now)) {
            return $salePrice;
        }

        return $cataloguePrice;
    }
}
