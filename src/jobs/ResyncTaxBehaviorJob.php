<?php

declare(strict_types=1);

namespace roogul\handoff\jobs;

use Craft;
use craft\i18n\Translation;
use craft\queue\BaseJob;
use roogul\handoff\Plugin;

/**
 * Queues a Stripe re-sync for every product whose Prices carry a different tax behaviour from
 * the current setting. Runs in the queue so a settings save or project-config apply stays fast
 * with many products. Does nothing when every product is already up to date.
 */
class ResyncTaxBehaviorJob extends BaseJob
{
    /**
     * Unused: the stored setting is read when the job runs (Products::currentTaxBehavior()), so
     * two quick changes end on the last one. Kept so jobs queued by an earlier build still
     * unserialise.
     */
    public string $taxBehavior = '';

    public function execute($queue): void
    {
        // From here on, a new change needs a new job: this one may already have read the value.
        Craft::$app->getCache()->delete(Plugin::TAX_RESYNC_PENDING_KEY);
        $products = Plugin::getInstance()->products;
        $products->queueResyncForTaxBehavior($products->currentTaxBehavior());
    }

    protected function defaultDescription(): ?string
    {
        return Translation::prep('handoff-by-roogul', 'Re-sync products with Stripe after a tax behaviour change');
    }
}
