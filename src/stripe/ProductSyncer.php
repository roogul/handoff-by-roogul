<?php

declare(strict_types=1);

namespace roogul\handoff\stripe;

use Stripe\Exception\InvalidRequestException;
use Stripe\StripeClient;

/**
 * Creates and updates Stripe Products. Prices are immutable, so price changes archive the old Price.
 */
final class ProductSyncer
{
    public function __construct(private readonly StripeClient $client)
    {
    }

    public function sync(ProductSnapshot $snapshot): SyncResult
    {
        try {
            return $this->syncOnce($snapshot);
        } catch (InvalidRequestException $e) {
            if ($snapshot->imageUrl && stripos($e->getMessage(), 'image') !== false) {
                return $this->syncOnce($snapshot->withoutImage());
            }
            throw $e;
        }
    }

    public function archive(string $productId): void
    {
        $this->client->products->update($productId, ['active' => false]);
    }

    private function syncOnce(ProductSnapshot $snapshot): SyncResult
    {
        $archived = false;

        if ($snapshot->stripeProductId === null || $snapshot->stripeProductId === '') {
            $product = $this->client->products->create(ProductPayloads::create($snapshot));
            $priceId = is_string($product->default_price)
                ? $product->default_price
                : (string)$product->default_price->id;
            $seed = new ProductSnapshot(
                $snapshot->entryId,
                $snapshot->siteId,
                $snapshot->name,
                $snapshot->description,
                $snapshot->imageUrl,
                $snapshot->price,
                $snapshot->currency,
                $snapshot->taxCode,
                $snapshot->taxBehavior,
                $product->id,
                $priceId,
                $snapshot->price,
                $snapshot->currency,
                $snapshot->taxBehavior,
                $snapshot->offerPrice,
                null,
                null,
                $snapshot->salePrice,
                null,
                null,
            );
            $offer = $this->syncSecondaryPrice($seed, 'offer');
            $sale = $this->syncSecondaryPrice($seed, 'sale');

            return new SyncResult(
                $product->id,
                $priceId,
                $snapshot->price,
                $snapshot->currency,
                $snapshot->taxBehavior,
                false,
                $offer['id'],
                $offer['amount'],
                $sale['id'],
                $sale['amount'],
            );
        }

        $this->client->products->update($snapshot->stripeProductId, ProductPayloads::update($snapshot));
        $priceId = (string)$snapshot->stripePriceId;

        if (ProductPayloads::needsNewPrice($snapshot)) {
            $price = $this->client->prices->create(ProductPayloads::newPrice($snapshot));
            $this->client->products->update($snapshot->stripeProductId, [
                'default_price' => $price->id,
            ]);
            if ($priceId !== '') {
                $this->client->prices->update($priceId, ['active' => false]);
                $archived = true;
            }
            $priceId = $price->id;
        }

        $offer = $this->syncSecondaryPrice($snapshot, 'offer');
        $sale = $this->syncSecondaryPrice($snapshot, 'sale');

        return new SyncResult(
            $snapshot->stripeProductId,
            $priceId,
            $snapshot->price,
            $snapshot->currency,
            $snapshot->taxBehavior,
            $archived,
            $offer['id'],
            $offer['amount'],
            $sale['id'],
            $sale['amount'],
        );
    }

    /**
     * @param 'offer'|'sale' $role
     * @return array{id: ?string, amount: ?int}
     */
    private function syncSecondaryPrice(ProductSnapshot $snapshot, string $role): array
    {
        if ($role === 'offer') {
            $amount = $snapshot->offerPrice;
            $existingId = $snapshot->stripeOfferPriceId ? (string)$snapshot->stripeOfferPriceId : '';
            $needsNew = ProductPayloads::needsNewOfferPrice($snapshot);
            $create = static fn(ProductSnapshot $s) => ProductPayloads::newOfferPrice($s);
        } else {
            $amount = $snapshot->salePrice;
            $existingId = $snapshot->stripeSalePriceId ? (string)$snapshot->stripeSalePriceId : '';
            $needsNew = ProductPayloads::needsNewSalePrice($snapshot);
            $create = static fn(ProductSnapshot $s) => ProductPayloads::newSalePrice($s);
        }

        if ($amount === null || $amount < 1) {
            if ($existingId !== '') {
                $this->client->prices->update($existingId, ['active' => false]);
            }

            return ['id' => null, 'amount' => null];
        }

        if (!$needsNew && $existingId !== '') {
            return ['id' => $existingId, 'amount' => $amount];
        }

        $price = $this->client->prices->create($create($snapshot));
        if ($existingId !== '') {
            $this->client->prices->update($existingId, ['active' => false]);
        }

        return ['id' => $price->id, 'amount' => $amount];
    }
}
