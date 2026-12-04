<?php

declare(strict_types=1);

namespace roogul\handoff\jobs;

use craft\helpers\Queue as QueueHelper;
use craft\i18n\Translation;
use craft\queue\BaseJob;
use roogul\handoff\errors\ProductSyncBusyException;
use roogul\handoff\Plugin;

class ArchiveProductJob extends BaseJob
{
    private const MAX_BUSY_RETRIES = 10;
    private const BUSY_DELAY_SECONDS = 30;

    public string $stripeProductId = '';
    public ?int $entryId = null;
    public ?int $fieldId = null;
    public int $busyRetries = 0;
    /** A follow-up check after a sync created the Product: archives only if it's no longer for sale. */
    public bool $recheck = false;

    public function execute($queue): void
    {
        if ($this->stripeProductId === '') {
            return;
        }
        try {
            Plugin::getInstance()->products->archiveFromQueue($this->stripeProductId, $this->entryId, $this->fieldId);
        } catch (ProductSyncBusyException $e) {
            if ($this->busyRetries >= self::MAX_BUSY_RETRIES) {
                throw $e;
            }
            QueueHelper::push(new self([
                'stripeProductId' => $this->stripeProductId,
                'entryId' => $this->entryId,
                'fieldId' => $this->fieldId,
                'busyRetries' => $this->busyRetries + 1,
                'recheck' => $this->recheck,
            ]), null, self::BUSY_DELAY_SECONDS);
        }
    }

    protected function defaultDescription(): ?string
    {
        return $this->recheck
            ? Translation::prep('handoff-by-roogul', 'Check a new Stripe product is still for sale')
            : Translation::prep('handoff-by-roogul', 'Archive a Stripe product');
    }
}
