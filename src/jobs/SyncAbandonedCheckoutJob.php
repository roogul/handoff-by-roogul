<?php

declare(strict_types=1);

namespace roogul\handoff\jobs;

use craft\i18n\Translation;
use craft\queue\BaseJob;
use roogul\handoff\Plugin;

class SyncAbandonedCheckoutJob extends BaseJob
{
    public string $email = '';
    public string $stripeCheckoutSessionId = '';
    public int $amountTotal = 0;
    public string $currency = '';
    /** @var list<string> */
    public array $productTitles = [];
    public bool $marketingOptIn = false;
    /** @var list<string> */
    public array $tags = [];

    public function execute($queue): void
    {
        Plugin::getInstance()->crm->syncAbandonedCheckout(
            $this->email,
            $this->stripeCheckoutSessionId,
            $this->amountTotal,
            $this->currency,
            $this->productTitles,
            $this->marketingOptIn,
            $this->tags,
        );
    }

    protected function defaultDescription(): ?string
    {
        return Translation::prep('handoff-by-roogul', 'Sync abandoned checkout to GoHighLevel');
    }
}
