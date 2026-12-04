<?php

declare(strict_types=1);

namespace roogul\handoff\jobs;

use craft\helpers\Queue as QueueHelper;
use craft\i18n\Translation;
use craft\queue\BaseJob;
use roogul\handoff\errors\ProductSyncBusyException;
use roogul\handoff\Plugin;

class SyncProductJob extends BaseJob
{
    private const MAX_BUSY_RETRIES = 10;
    private const BUSY_DELAY_SECONDS = 30;

    public int $entryId = 0;
    public int $siteId = 0;
    public int $fieldId = 0;
    /** Queued by a tax behaviour re-sync: skipped if the product has caught up since. */
    public bool $taxResync = false;
    public int $busyRetries = 0;

    public function execute($queue): void
    {
        try {
            Plugin::getInstance()->products->syncEntry($this->entryId, $this->siteId, $this->fieldId, $this->taxResync);
        } catch (ProductSyncBusyException $e) {
            if ($this->busyRetries >= self::MAX_BUSY_RETRIES) {
                throw $e;
            }
            // The sync that's running may have read the entry before the edit that queued this
            // job, so sync again once it has finished.
            QueueHelper::push(new self([
                'entryId' => $this->entryId,
                'siteId' => $this->siteId,
                'fieldId' => $this->fieldId,
                'taxResync' => $this->taxResync,
                'busyRetries' => $this->busyRetries + 1,
            ]), null, self::BUSY_DELAY_SECONDS);
        }
    }

    protected function defaultDescription(): ?string
    {
        return Translation::prep('handoff-by-roogul', 'Sync a digital product with Stripe');
    }
}
