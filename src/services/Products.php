<?php

declare(strict_types=1);

namespace roogul\handoff\services;

use Craft;
use craft\base\Component;
use craft\elements\Asset;
use craft\elements\Entry;
use craft\fields\Assets;
use craft\fields\PlainText;
use craft\db\Query;
use craft\db\Table;
use craft\helpers\ElementHelper;
use craft\helpers\Json;
use craft\helpers\Queue as QueueHelper;
use roogul\handoff\domain\OfferSelection;
use roogul\handoff\domain\ProductKind;
use roogul\handoff\domain\UpsellPricing;
use roogul\handoff\elements\Order;
use roogul\handoff\errors\ProductSyncBusyException;
use roogul\handoff\fields\DigitalProductField;
use roogul\handoff\jobs\ArchiveProductJob;
use roogul\handoff\jobs\SyncProductJob;
use roogul\handoff\models\DigitalProduct;
use roogul\handoff\models\Settings;
use roogul\handoff\models\SyncState;
use roogul\handoff\Plugin;
use roogul\handoff\records\ProductSyncRecord;
use roogul\handoff\stripe\PartialSyncException;
use roogul\handoff\stripe\ProductSnapshot;
use roogul\handoff\stripe\ProductSyncer;
use roogul\handoff\stripe\StripeClientFactory;
use yii\base\InvalidArgumentException;

class Products extends Component
{
    public const PURCHASABLE = 'purchasable';
    public const PRICE_SYNC_PENDING = 'price-sync-pending';
    public const UNAVAILABLE = 'unavailable';
    /** How long a product waits in PRICE_SYNC_PENDING after its last save before it's withdrawn. */
    public const PRICE_SYNC_GRACE_SECONDS = 900;

    /**
     * Queue priority for re-syncing the whole catalogue (a tax behaviour change): after delivery
     * emails (1024) and admin alerts (2048), so a large catalogue doesn't hold up deliveries.
     */
    public const BULK_SYNC_PRIORITY = 4096;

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
        return $this->purchasability($entry) === self::PURCHASABLE;
    }

    /**
     * PURCHASABLE, PRICE_SYNC_PENDING (sellable once the Stripe sync job has caught up with a
     * price edit), or UNAVAILABLE.
     */
    public function purchasability(Entry $entry): string
    {
        if (ElementHelper::isDraftOrRevision($entry)) {
            return self::UNAVAILABLE;
        }
        if ($entry->getStatus() !== Entry::STATUS_LIVE) {
            return self::UNAVAILABLE;
        }
        if ((int)$entry->siteId !== (int)Craft::$app->getSites()->getCurrentSite()->id) {
            return self::UNAVAILABLE;
        }

        $product = $this->value($entry);
        if ($product === null || $product->price === null || $product->price < 1) {
            return self::UNAVAILABLE;
        }
        if (ProductKind::requiresFiles($product->kind) && $product->fileIds === []) {
            return self::UNAVAILABLE;
        }
        if ($product->syncStatus !== 'synced' || !$product->stripePriceId) {
            return self::UNAVAILABLE;
        }
        // Tax behaviour is not compared: the buyer still pays the amount shown, and a settings
        // change queues a re-sync (Plugin::init(), project config listener).
        $settings = Plugin::getInstance()->getSettings();
        if (!$product->syncedPricesMatch(strtoupper($product->currency ?: $settings->currency), null)) {
            // A price edit (or a newly added sale) waits for the sync job. If the job hasn't
            // caught up well after the last save, it failed or the queue is stopped: stop
            // offering the product rather than holding buyers' carts indefinitely.
            return self::syncIsOverdue($entry->dateUpdated, time())
                ? self::UNAVAILABLE
                : self::PRICE_SYNC_PENDING;
        }
        // Prices match but no sale Price exists: inconsistent sync state, never charge the
        // catalogue price for a product shown on sale.
        if ($product->isOnSale() && (!$product->stripeSalePriceId || $product->stripeSalePriceId === '')) {
            return self::UNAVAILABLE;
        }

        return self::PURCHASABLE;
    }

    /**
     * Whether a price sync that should have followed the entry's last save is overdue.
     *
     * @internal Public for unit tests.
     */
    public static function syncIsOverdue(?\DateTimeInterface $entryUpdated, int $now): bool
    {
        return $entryUpdated === null || $now - $entryUpdated->getTimestamp() > self::PRICE_SYNC_GRACE_SECONDS;
    }

    /**
     * Queues a Stripe re-sync for every synced product whose Prices were created with a
     * different tax behaviour.
     *
     * @return int Products queued
     */
    public function queueResyncForTaxBehavior(string $taxBehavior): int
    {
        $queued = 0;
        $failed = 0;
        foreach ($this->staleTaxBehaviorRows($taxBehavior) as $row) {
            // One bad row must not stop the rest from being re-synced.
            try {
                $target = $this->resyncTarget($row);
                if ($target === null) {
                    continue;
                }
                $this->queueSync($target[0], $target[1], true);
                $queued++;
            } catch (\Throwable $e) {
                $failed++;
                Craft::error('Could not queue a tax-behaviour re-sync for entry ' . $row['entryId'] . ': ' . $e->getMessage(), __METHOD__);
            }
        }
        if ($queued > 0) {
            // These products stay "stale" until their own sync jobs run, which can take a while
            // on a large catalogue. Meanwhile the self-heal checks mustn't queue them all again.
            Craft::$app->getCache()->set(self::taxResyncBatchKey($taxBehavior), true, 2 * 3600);
        }
        if ($failed > 0) {
            // Fail the job so it can be retried from the queue manager. A retry only picks up the
            // products that are still on the old tax behaviour.
            throw new \RuntimeException($failed . ' product(s) could not be queued for a tax-behaviour re-sync (' . $queued . ' queued). Retry this job, or run `php craft handoff-by-roogul/sync`.');
        }

        return $queued;
    }

    /** Whether any product a re-sync would act on still has Prices with another tax behaviour. */
    public function hasStaleTaxBehavior(string $taxBehavior): bool
    {
        foreach ($this->staleTaxBehaviorRows($taxBehavior) as $row) {
            try {
                if ($this->resyncTarget($row) !== null) {
                    return true;
                }
            } catch (\Throwable) {
                return true;
            }
        }

        return false;
    }

    /**
     * Products whose Stripe Prices carry a different tax behaviour, counting only those a
     * re-sync would act on (rows left by a deleted entry or a removed field are ignored).
     */
    public function staleTaxBehaviorCount(string $taxBehavior): int
    {
        $count = 0;
        foreach ($this->staleTaxBehaviorRows($taxBehavior) as $row) {
            try {
                if ($this->resyncTarget($row) !== null) {
                    $count++;
                }
            } catch (\Throwable) {
                // Can't tell, so it still needs attention.
                $count++;
            }
        }

        return $count;
    }

    /**
     * The tax behaviour in use, read from storage rather than the settings model.
     *
     * The settings model is loaded once per process, and Craft's web queue runner runs job after
     * job in one process. A change saved after the runner started wouldn't show in getSettings(),
     * so a re-sync would quietly do nothing, or re-sync products with the old value.
     */
    public function currentTaxBehavior(): string
    {
        $plugin = Plugin::getInstance();
        $allowed = ['inclusive', 'exclusive'];
        try {
            // Same precedence as Plugins::createPlugin(): `pluginConfigs` in config/app.php, then
            // config/handoff-by-roogul.php, then project config.
            $plugins = Craft::$app->getPlugins();
            if (isset($plugins->pluginConfigs[$plugin->handle]['settings']['taxBehavior'])) {
                $value = $plugins->pluginConfigs[$plugin->handle]['settings']['taxBehavior'];
                return in_array($value, $allowed, true) ? $value : $plugin->getSettings()->taxBehavior;
            }
            $file = Craft::$app->getConfig()->getConfigFromFile($plugin->handle);
            if (array_key_exists('taxBehavior', $file)) {
                return in_array($file['taxBehavior'], $allowed, true) ? $file['taxBehavior'] : $plugin->getSettings()->taxBehavior;
            }
            $raw = (new Query())
                ->select(['value'])
                ->from(Table::PROJECTCONFIG)
                ->where(['path' => 'plugins.' . $plugin->handle . '.settings.taxBehavior'])
                ->scalar();
            if (is_string($raw)) {
                $value = Json::decodeIfJson($raw);
                if (in_array($value, $allowed, true)) {
                    return $value;
                }
            }
        } catch (\Throwable $e) {
            Craft::warning('Could not read the stored tax behaviour, using the loaded setting: ' . $e->getMessage(), __METHOD__);
        }

        // Never saved: the plugin runs on the model default.
        return $plugin->getSettings()->taxBehavior ?: (new Settings())->taxBehavior;
    }

    /** Cache key set while the product syncs of a tax re-sync to this value are queued. */
    public static function taxResyncBatchKey(string $taxBehavior): string
    {
        return 'handoff-by-roogul:tax-resync-batch:' . $taxBehavior;
    }

    /** Whether this product's Stripe Prices still carry a different tax behaviour. */
    public function taxBehaviorIsStale(int $entryId, int $fieldId, string $taxBehavior): bool
    {
        return ProductSyncRecord::find()
            ->where(['entryId' => $entryId, 'fieldId' => $fieldId, 'syncStatus' => 'synced'])
            ->andWhere(['not', ['syncedTaxBehavior' => null]])
            ->andWhere(['not', ['syncedTaxBehavior' => $taxBehavior]])
            ->exists();
    }

    /** @return list<array{entryId: int|string, fieldId: int|string}> */
    private function staleTaxBehaviorRows(string $taxBehavior): array
    {
        return ProductSyncRecord::find()
            ->select(['entryId', 'fieldId'])
            ->where(['syncStatus' => 'synced'])
            ->andWhere(['not', ['syncedTaxBehavior' => null]])
            ->andWhere(['not', ['syncedTaxBehavior' => $taxBehavior]])
            ->asArray()
            ->all();
    }

    /**
     * The live entry and product field a sync row belongs to, or null when the entry is gone
     * or its layout no longer has that field.
     *
     * @param array{entryId: int|string, fieldId: int|string} $row
     * @return array{0: Entry, 1: DigitalProductField}|null
     */
    private function resyncTarget(array $row): ?array
    {
        $entry = Entry::find()
            ->id((int)$row['entryId'])
            ->site('*')
            ->unique()
            ->status(null)
            ->drafts(false)
            ->provisionalDrafts(false)
            ->revisions(false)
            ->one();
        // The layout's own copy of the field, so a per-layout handle override is honoured.
        $field = $entry !== null ? $this->productField($entry) : null;
        if ($entry === null || $field === null || (int)$field->id !== (int)$row['fieldId']) {
            return null;
        }

        return [$entry, $field];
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
            $entry = Entry::find()
                ->id($id)
                ->siteId((int)$primary->siteId)
                ->status(Entry::STATUS_LIVE)
                ->drafts(false)
                ->revisions(false)
                ->one();
            if ($entry && $this->isOfferableAsUpsell($entry)) {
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

    /**
     * Any purchasable product can be an upsell. Its Offer price is optional: without one, the
     * regular or sale price is offered. A set Offer price must have synced to Stripe first.
     */
    public function isOfferableAsUpsell(Entry $entry): bool
    {
        $product = $this->value($entry);

        return UpsellPricing::isOfferable(
            $this->isPurchasable($entry),
            $product?->offerPrice,
            // A stale Offer Price would charge the old offer amount; treat it as not synced.
            $product !== null && $product->syncedOfferPriceMatches() ? $product->stripeOfferPriceId : null,
        );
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

    /**
     * @param bool $taxResync Part of a tax behaviour re-sync: queued at a low priority, and
     *     skipped when it runs if the product has caught up by then
     */
    public function queueSync(Entry $entry, DigitalProductField $field, bool $taxResync = false): void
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

        $job = new SyncProductJob([
            'entryId' => (int)$entry->id,
            'siteId' => (int)$entry->siteId,
            'fieldId' => (int)$field->id,
            'taxResync' => $taxResync,
        ]);
        if ($taxResync) {
            QueueHelper::push($job, self::BULK_SYNC_PRIORITY);
        } else {
            Craft::$app->getQueue()->push($job);
        }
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

    /**
     * @param bool $onlyIfTaxStale Do nothing unless the product's Prices still carry a different
     *     tax behaviour (a queued tax re-sync that another sync has already covered)
     * @throws ProductSyncBusyException when another sync of this product is running
     */
    public function syncEntry(int $entryId, int $siteId, int $fieldId, bool $onlyIfTaxStale = false): void
    {
        $field = Craft::$app->getFields()->getFieldById($fieldId);
        if (!$field instanceof DigitalProductField) {
            return;
        }

        $this->withProductLock($fieldId, $entryId, function() use ($entryId, $siteId, $field, $fieldId, $onlyIfTaxStale) {
            if ($onlyIfTaxStale && !$this->taxBehaviorIsStale($entryId, $fieldId, $this->currentTaxBehavior())) {
                return;
            }
            $this->syncEntryLocked($entryId, $siteId, $field);
        });
    }

    /**
     * Archives a product's Stripe Product from the queue. Takes the same lock as a sync, and
     * skips the archive if the entry has become sellable again since the job was queued (the
     * re-enable queued a sync, which would otherwise race this job).
     *
     * @throws ProductSyncBusyException when a sync of this product is running
     */
    public function archiveFromQueue(string $stripeProductId, ?int $entryId, ?int $fieldId): void
    {
        if (!$entryId || !$fieldId) {
            $this->archiveProduct($stripeProductId, $entryId, $fieldId);
            return;
        }
        $this->withProductLock($fieldId, $entryId, function() use ($stripeProductId, $entryId, $fieldId) {
            if ($this->sellableNow($entryId, $fieldId)) {
                return;
            }
            $this->archiveProduct($stripeProductId, $entryId, $fieldId);
        });
    }

    /**
     * Whether the entry is live in some site and its product (in this field) can be sold. Read
     * fresh, so call it while holding the product's lock.
     */
    private function sellableNow(int $entryId, int $fieldId): bool
    {
        // Every site it's live in: if the field is translatable, one site's value can be
        // sellable while another's isn't.
        $entries = Entry::find()
            ->id($entryId)
            ->site('*')
            ->status(Entry::STATUS_LIVE)
            ->drafts(false)
            ->provisionalDrafts(false)
            ->revisions(false)
            ->all();
        foreach ($entries as $entry) {
            if ((int)$this->productField($entry)?->id !== $fieldId) {
                continue;
            }
            $product = $this->value($entry);
            if ($product !== null && $product->price !== null && $product->price >= 1 && $this->hasDeliverable($product)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Archives a Product this sync has just created or updated if the entry stopped being
     * sellable while Stripe was being called (disabled, trashed, price or files removed).
     *
     * The save that did that queued an archive only if a Product was already recorded. On a
     * first sync none was, so without this check the new Product would stay active in Stripe.
     *
     * A change committed after this check normally queues its own archive, since the record
     * exists by then. But a save running in a longer transaction (applying a draft, saving
     * several entries from the index) can read from a snapshot taken before the record was
     * written and miss it. So when this sync created the Product, the check runs once more
     * from the queue a minute later, under the lock; it does nothing if the entry is sellable.
     *
     * @param bool $created This sync created the Stripe Product
     */
    private function archiveIfNoLongerSellable(string $stripeProductId, int $entryId, int $fieldId, bool $created): void
    {
        if ($stripeProductId === '') {
            return;
        }
        $job = new ArchiveProductJob([
            'stripeProductId' => $stripeProductId,
            'entryId' => $entryId,
            'fieldId' => $fieldId,
        ]);
        if ($this->sellableNow($entryId, $fieldId)) {
            if ($created) {
                $job->recheck = true;
                QueueHelper::push($job, null, 60);
            }
            return;
        }
        try {
            $this->archiveProduct($stripeProductId, $entryId, $fieldId);
        } catch (\Throwable $e) {
            Craft::warning('Entry ' . $entryId . ' stopped being sellable during its Stripe sync, and archiving Stripe Product ' . $stripeProductId . ' failed: ' . $e->getMessage() . '. Queued to try again.', __METHOD__);
            QueueHelper::push($job);
        }
    }

    /** archiveIfNoLongerSellable() on a failure path: never hides the sync's own exception. */
    private function archiveIfNoLongerSellableQuietly(string $stripeProductId, int $entryId, int $fieldId, bool $created): void
    {
        try {
            $this->archiveIfNoLongerSellable($stripeProductId, $entryId, $fieldId, $created);
        } catch (\Throwable $e) {
            Craft::error('Could not check whether entry ' . $entryId . ' is still sellable after its Stripe sync: ' . $e->getMessage(), __METHOD__);
        }
    }

    /**
     * Runs $work while holding this product's sync lock. Two syncs that read the same stored
     * state would each replace its Prices, and the later save would overwrite the earlier one's
     * IDs with Prices it had already archived.
     *
     * @throws ProductSyncBusyException
     */
    private function withProductLock(int $fieldId, int $entryId, callable $work): void
    {
        $mutex = Craft::$app->getMutex();
        $lock = 'handoff-by-roogul:product-sync:' . $fieldId . ':' . $entryId;
        if (!$mutex->acquire($lock, 15)) {
            throw new ProductSyncBusyException('Another sync of entry ' . $entryId . ' is running.');
        }
        try {
            $work();
        } finally {
            try {
                $mutex->release($lock);
            } catch (\Throwable) {
                // Released when the connection closes.
            }
        }
    }

    private function syncEntryLocked(int $entryId, int $siteId, DigitalProductField $field): void
    {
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

        // Only the layout's product field (the first Digital Product field) is sold. Syncing
        // another one would push the product field's data under this field's row, and then
        // archive the live Stripe Product because this field isn't the one being sold.
        if ((int)$this->productField($entry)?->id !== (int)$field->id) {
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
            taxBehavior: $this->currentTaxBehavior(),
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

        $created = $snapshot->stripeProductId === null || $snapshot->stripeProductId === '';
        $syncer = new ProductSyncer((new StripeClientFactory())->make($secret));
        try {
            $result = $syncer->sync($snapshot);
        } catch (PartialSyncException $e) {
            // Stripe changed something before failing. Store its state as it now stands, with
            // the error, so the next sync carries on from there.
            $this->warnLeftActive($syncer, $entry);
            $this->recordFailure($field, $entry, $product, $e, new SyncState(
                $e->productId,
                $e->priceId,
                $e->price,
                strtoupper($e->currency),
                $e->taxBehavior,
                'error',
                $e->getMessage(),
                $e->offerPriceId,
                $e->offerPrice,
                $e->salePriceId,
                $e->salePrice,
            ));
            $this->archiveIfNoLongerSellableQuietly($e->productId, $entryId, (int)$field->id, $created);
            throw $e;
        } catch (\Throwable $e) {
            // Any failure (not only Stripe API errors) is shown on the entry and stops sales,
            // rather than leaving the product 'synced' with Prices that no longer match.
            $this->warnLeftActive($syncer, $entry);
            $this->recordFailure($field, $entry, $product, $e);
            throw $e;
        }

        $this->warnLeftActive($syncer, $entry);
        $state = new SyncState(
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
        );
        try {
            $this->storeSync($field, $entry, $product, $state);
        } catch (\Throwable $e) {
            // The sync row couldn't be written, and Stripe has already changed. Try once more to
            // keep the new IDs (marked as an error), so the next sync doesn't start from Prices
            // it has archived.
            $this->recordFailure($field, $entry, $product, $e, $state->withError($e->getMessage()));
            $this->archiveIfNoLongerSellableQuietly($result->productId, $entryId, (int)$field->id, $created);
            throw $e;
        }

        $this->archiveIfNoLongerSellable($result->productId, $entryId, (int)$field->id, $created);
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
                    // A layout with two Digital Product fields sells only the first.
                    if (!$entry || (int)$this->productField($entry)?->id !== (int)$field->id) {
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

    private function warnLeftActive(ProductSyncer $syncer, Entry $entry): void
    {
        foreach ($syncer->leftActive() as $priceId) {
            Craft::warning('Stripe Price ' . $priceId . ' (entry ' . $entry->id . ') was replaced but could not be archived. It is no longer used; archive it in the Stripe dashboard.', __METHOD__);
        }
    }

    /** Stores the error without letting a second failure hide the original exception. */
    private function recordFailure(DigitalProductField $field, Entry $entry, DigitalProduct $product, \Throwable $e, ?SyncState $state = null): void
    {
        try {
            if ($state !== null) {
                $this->storeSync($field, $entry, $product, $state);
            } else {
                $this->markError($field, $entry, $product, mb_substr($e->getMessage(), 0, 1000));
            }
        } catch (\Throwable $inner) {
            Craft::error('Could not record the sync error for entry ' . $entry->id . ': ' . $inner->getMessage(), __METHOD__);
        }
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

        $this->saveEntryCopy($field, $entry, $state);
    }

    /**
     * Copies the sync state into the entry's field value. The sync table above is what counts
     * (DigitalProductField overlays it on every load), so a failure here is only logged.
     *
     * The entry is read again first. The copy loaded before the Stripe calls is seconds old, and
     * saving it would overwrite an edit made meanwhile (price, title, status, even a deletion).
     */
    private function saveEntryCopy(DigitalProductField $field, Entry $loaded, SyncState $state): void
    {
        try {
            $entry = Entry::find()
                ->id((int)$loaded->id)
                ->siteId((int)$loaded->siteId)
                ->status(null)
                ->drafts(false)
                ->provisionalDrafts(false)
                ->revisions(false)
                ->one();
            // The layout's own copy of the field: a layout can give it a different handle, and
            // $field (from Fields::getFieldById) only knows the global one.
            $layoutField = $entry !== null ? $this->productField($entry) : null;
            if ($layoutField === null || (int)$layoutField->id !== (int)$field->id) {
                return;
            }
            $product = $entry->getFieldValue($layoutField->handle);
            if (!$product instanceof DigitalProduct) {
                return;
            }
            $product->applySync($state);
            $entry->setFieldValue($layoutField->handle, $product);
            $this->suppressSync = true;
            try {
                Craft::$app->getElements()->saveElement($entry, false, false, false);
            } finally {
                $this->suppressSync = false;
            }
        } catch (\Throwable $e) {
            Craft::warning('Entry ' . $loaded->id . ': the Stripe sync was recorded, but its copy on the entry could not be saved: ' . $e->getMessage(), __METHOD__);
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
