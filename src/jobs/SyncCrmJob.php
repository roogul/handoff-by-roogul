<?php

declare(strict_types=1);

namespace roogul\handoff\jobs;

use craft\i18n\Translation;
use craft\queue\BaseJob;
use roogul\handoff\Plugin;

class SyncCrmJob extends BaseJob
{
    public int $orderId = 0;
    public bool $marketingOptIn = false;

    public function execute($queue): void
    {
        Plugin::getInstance()->crm->syncOrder($this->orderId, $this->marketingOptIn);
    }

    protected function defaultDescription(): ?string
    {
        return Translation::prep('handoff-by-roogul', 'Sync buyer to CRM');
    }
}
