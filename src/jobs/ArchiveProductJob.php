<?php

declare(strict_types=1);

namespace roogul\handoff\jobs;

use craft\i18n\Translation;
use craft\queue\BaseJob;
use roogul\handoff\Plugin;

class ArchiveProductJob extends BaseJob
{
    public string $stripeProductId = '';
    public ?int $entryId = null;
    public ?int $fieldId = null;

    public function execute($queue): void
    {
        if ($this->stripeProductId === '') {
            return;
        }
        Plugin::getInstance()->products->archiveProduct($this->stripeProductId, $this->entryId, $this->fieldId);
    }

    protected function defaultDescription(): ?string
    {
        return Translation::prep('handoff-by-roogul', 'Archive a Stripe product');
    }
}
