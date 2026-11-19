<?php

declare(strict_types=1);

namespace roogul\handoff\stripe;

use roogul\handoff\domain\PricePlan;

/**
 * Stripe Product and Price parameter builders. No Craft dependencies.
 */
final class ProductPayloads
{
    /** @return array<string, mixed> */
    public static function create(ProductSnapshot $snapshot): array
    {
        $params = [
            'name' => $snapshot->name,
            'active' => true,
            'tax_code' => $snapshot->taxCode,
            'metadata' => self::metadata($snapshot),
            'default_price_data' => self::priceData($snapshot),
        ];

        $params['description'] = $snapshot->description ?? $snapshot->name;

        if ($snapshot->imageUrl) {
            $params['images'] = [$snapshot->imageUrl];
        }

        return $params;
    }

    /** @return array<string, mixed> */
    public static function update(ProductSnapshot $snapshot): array
    {
        $params = [
            'name' => $snapshot->name,
            'active' => true,
            'tax_code' => $snapshot->taxCode,
            'description' => $snapshot->description ?? $snapshot->name,
            'metadata' => self::metadata($snapshot),
        ];

        if ($snapshot->imageUrl) {
            $params['images'] = [$snapshot->imageUrl];
        }

        return $params;
    }

    /** @return array<string, mixed> */
    public static function newPrice(ProductSnapshot $snapshot): array
    {
        return [
            'product' => $snapshot->stripeProductId,
            'currency' => strtolower($snapshot->currency),
            'unit_amount' => $snapshot->price,
            'tax_behavior' => $snapshot->taxBehavior,
        ];
    }

    public static function needsNewPrice(ProductSnapshot $snapshot): bool
    {
        return PricePlan::needsNewPrice(
            $snapshot->syncedPrice,
            $snapshot->syncedCurrency,
            $snapshot->syncedTaxBehavior,
            $snapshot->price,
            $snapshot->currency,
            $snapshot->taxBehavior,
            $snapshot->stripePriceId,
        );
    }

    /** @return array<string, mixed> */
    public static function newOfferPrice(ProductSnapshot $snapshot): array
    {
        return [
            'product' => $snapshot->stripeProductId,
            'currency' => strtolower($snapshot->currency),
            'unit_amount' => (int)$snapshot->offerPrice,
            'tax_behavior' => $snapshot->taxBehavior,
            'nickname' => 'Offer price',
            'metadata' => [
                'craftEntryId' => (string)$snapshot->entryId,
                'craftPriceRole' => 'offer',
            ],
        ];
    }

    public static function needsNewOfferPrice(ProductSnapshot $snapshot): bool
    {
        if ($snapshot->offerPrice === null || $snapshot->offerPrice < 1) {
            return false;
        }

        return PricePlan::needsNewPrice(
            $snapshot->syncedOfferPrice,
            $snapshot->syncedCurrency,
            $snapshot->syncedTaxBehavior,
            (int)$snapshot->offerPrice,
            $snapshot->currency,
            $snapshot->taxBehavior,
            $snapshot->stripeOfferPriceId,
        );
    }

    /** @return array<string, mixed> */
    public static function newSalePrice(ProductSnapshot $snapshot): array
    {
        return [
            'product' => $snapshot->stripeProductId,
            'currency' => strtolower($snapshot->currency),
            'unit_amount' => (int)$snapshot->salePrice,
            'tax_behavior' => $snapshot->taxBehavior,
            'nickname' => 'Sale price',
            'metadata' => [
                'craftEntryId' => (string)$snapshot->entryId,
                'craftPriceRole' => 'sale',
            ],
        ];
    }

    public static function needsNewSalePrice(ProductSnapshot $snapshot): bool
    {
        if ($snapshot->salePrice === null || $snapshot->salePrice < 1) {
            return false;
        }

        return PricePlan::needsNewPrice(
            $snapshot->syncedSalePrice,
            $snapshot->syncedCurrency,
            $snapshot->syncedTaxBehavior,
            (int)$snapshot->salePrice,
            $snapshot->currency,
            $snapshot->taxBehavior,
            $snapshot->stripeSalePriceId,
        );
    }

    /** @return array<string, string> */
    private static function metadata(ProductSnapshot $snapshot): array
    {
        return [
            'craftEntryId' => (string)$snapshot->entryId,
            'craftSiteId' => (string)$snapshot->siteId,
        ];
    }

    /** @return array<string, int|string> */
    private static function priceData(ProductSnapshot $snapshot): array
    {
        return [
            'currency' => strtolower($snapshot->currency),
            'unit_amount' => $snapshot->price,
            'tax_behavior' => $snapshot->taxBehavior,
        ];
    }
}
