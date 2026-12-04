<?php

declare(strict_types=1);

namespace roogul\handoff\stripe;

use Stripe\Exception\ApiErrorException;
use Stripe\Exception\InvalidRequestException;
use Stripe\StripeClient;

/**
 * Creates and updates Stripe Products. Prices are immutable, so price changes archive the old Price.
 */
final class ProductSyncer
{
    /** @var list<string> Old Prices this sync replaced but couldn't archive. */
    private array $leftActive = [];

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

    /**
     * Prices this sync replaced but couldn't archive in Stripe. Nothing in the plugin uses them
     * any more, but they stay active in Stripe until archived by hand.
     *
     * @return list<string>
     */
    public function leftActive(): array
    {
        return $this->leftActive;
    }

    private function syncOnce(ProductSnapshot $snapshot): SyncResult
    {
        $archived = false;

        if ($snapshot->stripeProductId === null || $snapshot->stripeProductId === '') {
            $product = $this->client->products->create(ProductPayloads::create($snapshot), StripeClientFactory::idempotent());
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
            // The Product exists now. If an offer or sale Price fails, its IDs are kept (in
            // PartialSyncException) so the next sync doesn't create another Product.
            [$offer, $sale] = $this->syncSecondaryPrices($seed, $product->id, $priceId);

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
            $price = $this->client->prices->create(ProductPayloads::newPrice($snapshot), StripeClientFactory::idempotent());
            try {
                $this->client->products->update($snapshot->stripeProductId, [
                    'default_price' => $price->id,
                ]);
            } catch (ApiErrorException $e) {
                // Undo: the stored Price is still the default, so archive the new one and leave
                // the stored state as it was. The next sync starts the price change again.
                // (Keeping the new Price instead would mean re-sending a stored default on
                // later syncs, which Stripe rejects for good once that Price is archived.)
                $this->archiveQuietly($price->id);
                throw $e;
            }
            if ($priceId !== '') {
                $archived = $this->archiveQuietly($priceId);
            }
            $priceId = $price->id;
        }

        [$offer, $sale] = $this->syncSecondaryPrices($snapshot, $snapshot->stripeProductId, $priceId);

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
     * Syncs the offer Price, then the sale Price. If either fails, throws PartialSyncException
     * with the default Price and whatever is done so far, so the stored state matches Stripe.
     * A role that failed or wasn't reached keeps its old Price ID but no synced amount, so the
     * next sync creates a fresh Price for it with the new currency and tax behaviour, and
     * archives the old one.
     *
     * @return array{0: array{id: ?string, amount: ?int}, 1: array{id: ?string, amount: ?int}}
     */
    private function syncSecondaryPrices(ProductSnapshot $snapshot, string $productId, string $priceId): array
    {
        $offer = null;
        try {
            $offer = $this->syncSecondaryPrice($snapshot, 'offer');
            $sale = $this->syncSecondaryPrice($snapshot, 'sale');
        } catch (ApiErrorException $e) {
            throw new PartialSyncException(
                $productId,
                $priceId,
                $snapshot->price,
                $snapshot->currency,
                $snapshot->taxBehavior,
                $offer !== null ? $offer['id'] : $snapshot->stripeOfferPriceId,
                $offer !== null ? $offer['amount'] : null,
                $snapshot->stripeSalePriceId,
                null,
                $e,
            );
        }

        return [$offer, $sale];
    }

    /** Archives a Price this sync replaced. A failure here leaves it active but unused. */
    private function archiveQuietly(string $priceId): bool
    {
        try {
            $this->client->prices->update($priceId, ['active' => false]);
            return true;
        } catch (ApiErrorException) {
            $this->leftActive[] = $priceId;
            return false;
        }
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
                $this->archiveQuietly($existingId);
            }

            return ['id' => null, 'amount' => null];
        }

        if (!$needsNew && $existingId !== '') {
            return ['id' => $existingId, 'amount' => $amount];
        }

        $price = $this->client->prices->create($create($snapshot), StripeClientFactory::idempotent());
        if ($existingId !== '') {
            $this->archiveQuietly($existingId);
        }

        return ['id' => $price->id, 'amount' => $amount];
    }
}
