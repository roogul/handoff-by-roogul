<?php

declare(strict_types=1);

namespace roogul\handoff\services;

use Craft;
use craft\base\Component;
use craft\elements\Asset;
use craft\elements\Entry;
use craft\fields\Assets;
use craft\fields\PlainText;
use craft\helpers\ElementHelper;
use roogul\handoff\domain\OfferSelection;
use roogul\handoff\domain\ProductKind;
use roogul\handoff\elements\Order;
use roogul\handoff\fields\DigitalProductField;
use roogul\handoff\jobs\ArchiveProductJob;
use roogul\handoff\jobs\SyncProductJob;
use roogul\handoff\models\DigitalProduct;
use roogul\handoff\models\SyncState;
use roogul\handoff\Plugin;
use roogul\handoff\records\ProductSyncRecord;
use roogul\handoff\stripe\ProductSnapshot;
use roogul\handoff\stripe\ProductSyncer;
use roogul\handoff\stripe\StripeClientFactory;
use Stripe\Exception\ApiErrorException;
use yii\base\InvalidArgumentException;

class Products extends Component
{
    public bool $suppressSync = false;

    public function productField(Entry $entry): ?DigitalProductField
    {
        $layout = $entry->getFieldLayout();
        if ($layout === null) {
            return null;
        }
        foreach ($layout->getCustomFields() as $field) {
            if ($field instanceof DigitalProductField) {
                return $field;
            }
        }

        return null;
    }

    public function value(Entry $entry): ?DigitalProduct
    {
        $field = $this->productField($entry);
        if ($field === null) {
            return null;
        }
        $value = $entry->getFieldValue($field->handle);

        return $value instanceof DigitalProduct ? $value : null;
    }

    public function isPurchasable(Entry $entry): bool
    {
        if (ElementHelper::isDraftOrRevision($entry)) {
            return false;
        }
        if ($entry->getStatus() !== Entry::STATUS_LIVE) {
            return false;
        }
        if ((int)$entry->siteId !== (int)Craft::$app->getSites()->getCurrentSite()->id) {
            return false;
        }

        $product = $this->value($entry);
        if ($product === null || $product->price === null || $product->price < 1) {
            return false;
        }
        if (ProductKind::requiresFiles($product->kind) && $product->fileIds === []) {
            return false;
        }
        if ($product->syncStatus !== 'synced' || !$product->stripePriceId) {
            return false;
        }
        // On sale needs a synced sale Price; otherwise fall back is handled at checkout.
        if ($product->isOnSale() && (!$product->stripeSalePriceId || $product->stripeSalePriceId === '')) {
            return false;
        }

        return true;
    }

    public function effectiveStripePriceId(Entry $entry): ?string
    {
        $product = $this->value($entry);

        return $product?->effectiveStripePriceId();
    }

    public function syncState(int $fieldId, int $entryId): ?SyncState
    {
        $record = ProductSyncRecord::findOne(['fieldId' => $fieldId, 'entryId' => $entryId]);
        if ($record === null) {
            return null;
        }

        return new SyncState(
            $record->stripeProductId,
            $record->stripePriceId,
            $record->syncedPrice !== null ? (int)$record->syncedPrice : null,
            $record->syncedCurrency,
            $record->syncedTaxBehavior,
            (string)$record->syncStatus,
            $record->syncError,
            $record->stripeOfferPriceId,
            $record->syncedOfferPrice !== null ? (int)$record->syncedOfferPrice : null,
            $record->stripeSalePriceId ?? null,
            $record->syncedSalePrice !== null ? (int)$record->syncedSalePrice : null,
        );
    }

    /**
     * Upsells configured on the primary that are currently offerable.
     *
     * @return list<Entry>
     */
    public function validUpsells(Entry $primary): array
    {
        $product = $this->value($primary);
        if ($product === null || $product->upsellEntryIds === []) {
            return [];
        }

        $out = [];
        foreach ($product->upsellEntryIds as $id) {
            if ($id === (int)$primary->id) {
                continue;
            }
            // Downloads and sessions are never mixed in one checkout, so only offer the same kind.
            $entry = Entry::find()
                ->id($id)
                ->siteId((int)$primary->siteId)
                ->status(Entry::STATUS_LIVE)
                ->drafts(false)
                ->revisions(false)
                ->one();
            if ($entry && $this->isOfferableAsUpsell($entry) && $this->value($entry)?->kind === $product->kind) {
                $out[] = $entry;
            }
        }

        return $out;
    }

    /**
     * A product can be sold if it is a session, or a download with at least one file.
     */
    public function hasDeliverable(DigitalProduct $product): bool
    {
        if ($product->isSession()) {
            return true;
        }

        return $product->fileIds !== [];
    }

    public function hasValidUpsells(Entry $primary): bool
    {
        return $this->validUpsells($primary) !== [];
    }

    public function isOfferableAsUpsell(Entry $entry): bool
    {
        if (!$this->isPurchasable($entry)) {
            return false;
        }
        $product = $this->value($entry);
        if ($product === null || $product->offerPrice === null || $product->offerPrice < 1) {
            return false;
        }
        if ($product->price !== null && $product->offerPrice >= $product->price) {
            return false;
        }

        return is_string($product->stripeOfferPriceId) && $product->stripeOfferPriceId !== '';
    }

    /**
     * @param list<int> $selectedIds
     * @return list<Entry>
     */
    public function resolveSelectedUpsells(Entry $primary, array $selectedIds): array
    {
        $allowed = [];
        foreach ($this->validUpsells($primary) as $entry) {
            $allowed[(int)$entry->id] = $entry;
        }

        $out = [];
        foreach (OfferSelection::accepted(array_keys($allowed), $selectedIds) as $id) {
            $out[] = $allowed[$id];
        }

        return $out;
    }

    public function queueSync(Entry $entry, DigitalProductField $field): void
    {
        if (!$entry->id || ElementHelper::isDraftOrRevision($entry)) {
            return;
        }

        $enabled = Entry::find()
            ->id($entry->id)
            ->site('*')
            ->status(Entry::STATUS_LIVE)
            ->drafts(false)
            ->provisionalDrafts(false)
            ->revisions(false)
            ->exists();

        if (!$enabled) {
            $this->queueArchive($entry, $field);
            return;
        }

        $product = $entry->getFieldValue($field->handle);
        if (!$product instanceof DigitalProduct || $product->isEmpty() || $product->price === null || $product->price < 1 || !$this->hasDeliverable($product)) {
            $this->queueArchive($entry, $field);
            return;
        }

        Craft::$app->getQueue()->push(new SyncProductJob([
            'entryId' => (int)$entry->id,
            'siteId' => (int)$entry->siteId,
            'fieldId' => (int)$field->id,
        ]));
    }

    public function queueArchive(Entry $entry, DigitalProductField $field): void
    {
        $state = $entry->id && $field->id ? $this->syncState((int)$field->id, (int)$entry->id) : null;
        if ($state === null || !$state->stripeProductId) {
            return;
        }

        Craft::$app->getQueue()->push(new ArchiveProductJob([
            'stripeProductId' => $state->stripeProductId,
            'entryId' => (int)$entry->id,
            'fieldId' => (int)$field->id,
        ]));
    }

    public function syncEntry(int $entryId, int $siteId, int $fieldId): void
    {
        $field = Craft::$app->getFields()->getFieldById($fieldId);
        if (!$field instanceof DigitalProductField) {
            return;
        }

        $entry = Entry::find()
            ->id($entryId)
            ->siteId($siteId)
            ->status(null)
            ->drafts(false)
            ->provisionalDrafts(false)
            ->revisions(false)
            ->one();

        if (!$entry) {
            return;
        }

        $live = Entry::find()->id($entryId)->site('*')->status(Entry::STATUS_LIVE)->exists();
        if (!$live) {
            $this->archiveEntry($entry, $field);
            return;
        }

        $product = $this->value($entry);
        if ($product === null || $product->price === null || $product->price < 1 || !$this->hasDeliverable($product)) {
            $this->archiveEntry($entry, $field);
            return;
        }

        $settings = Plugin::getInstance()->getSettings();
        $secret = $settings->parsedSecretKey();
        if ($secret === null) {
            $this->markError($field, $entry, $product, 'Stripe secret key is not configured.');
            throw new \RuntimeException('Stripe secret key is not configured.');
        }

        $snapshot = new ProductSnapshot(
            entryId: (int)$entry->id,
            siteId: (int)$entry->siteId,
            name: (string)$entry->title,
            description: $this->description($entry, $field),
            imageUrl: $this->imageUrl($entry, $field),
            price: $product->price,
            currency: strtoupper($product->currency ?: $settings->currency),
            taxCode: $product->taxCode,
            taxBehavior: $settings->taxBehavior,
            stripeProductId: $product->stripeProductId,
            stripePriceId: $product->stripePriceId,
            syncedPrice: $product->syncedPrice,
            syncedCurrency: $product->syncedCurrency,
            syncedTaxBehavior: $product->syncedTaxBehavior,
            offerPrice: $product->offerPrice,
            stripeOfferPriceId: $product->stripeOfferPriceId,
            syncedOfferPrice: $product->syncedOfferPrice,
            salePrice: $product->salePrice,
            stripeSalePriceId: $product->stripeSalePriceId,
            syncedSalePrice: $product->syncedSalePrice,
        );

        try {
            $result = (new ProductSyncer((new StripeClientFactory())->make($secret)))->sync($snapshot);
        } catch (ApiErrorException $e) {
            $this->markError($field, $entry, $product, $e->getMessage());
            throw $e;
        }

        $this->storeSync($field, $entry, $product, new SyncState(
            $result->productId,
            $result->priceId,
            $result->price,
            strtoupper($result->currency),
            $result->taxBehavior,
            'synced',
            null,
            $result->offerPriceId,
            $result->offerPrice,
            $result->salePriceId,
            $result->salePrice,
        ));
    }

    public function archiveProduct(string $stripeProductId, ?int $entryId, ?int $fieldId): void
    {
        $secret = Plugin::getInstance()->getSettings()->parsedSecretKey();
        if ($secret === null) {
            throw new InvalidArgumentException('Stripe secret key is not configured.');
        }

        (new ProductSyncer((new StripeClientFactory())->make($secret)))->archive($stripeProductId);

        if ($entryId && $fieldId) {
            $record = ProductSyncRecord::findOne(['fieldId' => $fieldId, 'entryId' => $entryId]);
            if ($record) {
                $record->syncStatus = 'archived';
                $record->syncError = null;
                $record->save(false);
            }
        }
    }

    public function syncAll(callable $log): int
    {
        $count = 0;
        foreach (Craft::$app->getFields()->getAllFields() as $field) {
            if (!$field instanceof DigitalProductField) {
                continue;
            }
            foreach (Craft::$app->getEntries()->getAllEntryTypes() as $type) {
                $layout = $type->getFieldLayout();
                $usesField = false;
                foreach ($layout?->getCustomFields() ?? [] as $custom) {
                    if ((int)$custom->id === (int)$field->id) {
                        $usesField = true;
                        break;
                    }
                }
                if (!$usesField) {
                    continue;
                }
                $entryIds = Entry::find()
                    ->typeId($type->id)
                    ->status(null)
                    ->drafts(false)
                    ->provisionalDrafts(false)
                    ->revisions(false)
                    ->site('*')
                    ->unique()
                    ->ids();
                foreach ($entryIds as $entryId) {
                    $entry = Entry::find()->id($entryId)->site('*')->status(null)->one();
                    if (!$entry) {
                        continue;
                    }
                    $log('Syncing entry ' . $entry->id . ' (' . $entry->title . ')');
                    try {
                        $this->syncEntry((int)$entry->id, (int)$entry->siteId, (int)$field->id);
                        $log('  synced');
                    } catch (\Throwable $e) {
                        $log('  error: ' . $e->getMessage());
                    }
                    $count++;
                }
            }
        }

        return $count;
    }

    private function archiveEntry(Entry $entry, DigitalProductField $field): void
    {
        $product = $this->value($entry);
        if ($product?->stripeProductId) {
            $this->archiveProduct($product->stripeProductId, (int)$entry->id, (int)$field->id);
        }
    }

    private function markError(DigitalProductField $field, Entry $entry, DigitalProduct $product, string $error): void
    {
        $this->storeSync($field, $entry, $product, new SyncState(
            $product->stripeProductId,
            $product->stripePriceId,
            $product->syncedPrice,
            $product->syncedCurrency,
            $product->syncedTaxBehavior,
            'error',
            $error,
            $product->stripeOfferPriceId,
            $product->syncedOfferPrice,
            $product->stripeSalePriceId,
            $product->syncedSalePrice,
        ));
    }

    private function storeSync(DigitalProductField $field, Entry $entry, DigitalProduct $product, SyncState $state): void
    {
        $record = ProductSyncRecord::findOne(['fieldId' => $field->id, 'entryId' => $entry->id]) ?? new ProductSyncRecord();
        $record->fieldId = (int)$field->id;
        $record->entryId = (int)$entry->id;
        $record->stripeProductId = $state->stripeProductId;
        $record->stripePriceId = $state->stripePriceId;
        $record->stripeOfferPriceId = $state->stripeOfferPriceId;
        $record->stripeSalePriceId = $state->stripeSalePriceId;
        $record->syncedPrice = $state->syncedPrice;
        $record->syncedOfferPrice = $state->syncedOfferPrice;
        $record->syncedSalePrice = $state->syncedSalePrice;
        $record->syncedCurrency = $state->syncedCurrency;
        $record->syncedTaxBehavior = $state->syncedTaxBehavior;
        $record->syncStatus = $state->status;
        $record->syncError = $state->error;
        $record->save(false);

        $product->applySync($state);
        $entry->setFieldValue($field->handle, $product);
        $this->suppressSync = true;
        try {
            Craft::$app->getElements()->saveElement($entry, false, false, false);
        } finally {
            $this->suppressSync = false;
        }
    }

    private function description(Entry $entry, DigitalProductField $productField): ?string
    {
        $layout = $entry->getFieldLayout();
        if ($layout === null) {
            return null;
        }
        foreach ($layout->getCustomFields() as $field) {
            if ($field->id === $productField->id) {
                continue;
            }
            if ($field instanceof PlainText) {
                $text = trim((string)$entry->getFieldValue($field->handle));
                if ($text !== '') {
                    return mb_substr($text, 0, 500);
                }
            }
            if (class_exists(\craft\ckeditor\Field::class) && $field instanceof \craft\ckeditor\Field) {
                $text = trim(strip_tags((string)$entry->getFieldValue($field->handle)));
                if ($text !== '') {
                    return mb_substr($text, 0, 500);
                }
            }
        }

        return null;
    }

    private function imageUrl(Entry $entry, DigitalProductField $productField): ?string
    {
        $layout = $entry->getFieldLayout();
        if ($layout === null) {
            return null;
        }
        foreach ($layout->getCustomFields() as $field) {
            if (!$field instanceof Assets || $field->id === $productField->id) {
                continue;
            }
            $query = $entry->getFieldValue($field->handle);
            if (!$query) {
                continue;
            }
            foreach ($query->all() as $asset) {
                if (!$asset instanceof Asset) {
                    continue;
                }
                $fs = $asset->getVolume()->getFs();
                if (!isset($fs->hasUrls) || !$fs->hasUrls) {
                    continue;
                }
                $url = $asset->getUrl();
                if (is_string($url) && preg_match('#^https?://#', $url)) {
                    return $url;
                }
            }
        }

        return null;
    }
}
