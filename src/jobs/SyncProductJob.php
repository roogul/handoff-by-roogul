<?php

declare(strict_types=1);

namespace roogul\handoff\jobs;

use craft\i18n\Translation;
use craft\queue\BaseJob;
use roogul\handoff\Plugin;

class SyncProductJob extends BaseJob
{
    public int $entryId = 0;
    public int $siteId = 0;
    public int $fieldId = 0;

    public function execute($queue): void
    {
        Plugin::getInstance()->products->syncEntry($this->entryId, $this->siteId, $this->fieldId);
    }

    protected function defaultDescription(): ?string
    {
        return Translation::prep('handoff-by-roogul', 'Sync a digital product with Stripe');
    }
}
