<?php

declare(strict_types=1);

namespace roogul\handoff\services;

use Craft;
use craft\base\Component;
use roogul\handoff\crm\BrevoAdapter;
use roogul\handoff\crm\BuyerPayload;
use roogul\handoff\crm\CrmAdapterInterface;
use roogul\handoff\crm\GhlAdapter;
use roogul\handoff\domain\CrmTags;
use roogul\handoff\elements\Order;
use roogul\handoff\events\OrderFulfilledEvent;
use roogul\handoff\jobs\SyncCrmJob;
use roogul\handoff\Plugin;
use roogul\handoff\records\OrderLineRecord;
use Throwable;

class Crm extends Component
{
    public const EVENT_AFTER_FULFIL = 'afterFulfil';

    /** Fires EVENT_AFTER_FULFIL, then queues the CRM sync. */
    public function queueAfterFulfil(Order $order): void
    {
        $this->fireAfterFulfil($order);
        $this->queueSync($order);
    }

    /**
     * Fires EVENT_AFTER_FULFIL for a new order. Fulfilment calls this at most once per order,
     * so listeners don't need to guard against repeats.
     */
    public function fireAfterFulfil(Order $order): void
    {
        if ($this->hasEventHandlers(self::EVENT_AFTER_FULFIL)) {
            $this->trigger(self::EVENT_AFTER_FULFIL, new OrderFulfilledEvent([
                'order' => $order,
                'marketingOptIn' => (bool)$order->marketingOptIn,
            ]));
        }
    }

    /** Queues the CRM sync for an order, when the CRM settings call for one. */
    public function queueSync(Order $order): void
    {
        $marketingOptIn = (bool)$order->marketingOptIn;
        if (!$this->shouldSync($marketingOptIn)) {
            return;
        }

        Craft::$app->getQueue()->push(new SyncCrmJob([
            'orderId' => (int)$order->id,
            'marketingOptIn' => $marketingOptIn,
        ]));
    }

    public function syncOrder(int $orderId, bool $marketingOptIn): void
    {
        $order = Order::find()->id($orderId)->status(null)->one();
        if (!$order instanceof Order || $order->email === null || $order->email === '') {
            return;
        }
        if (!$this->shouldSync($marketingOptIn)) {
            return;
        }

        $titles = [];
        $crmGhlTags = [];
        foreach (OrderLineRecord::find()->where(['orderId' => $order->id])->all() as $line) {
            $titles[] = (string)$line->titleSnapshot;
            $crmGhlTags = CrmTags::merge($crmGhlTags, CrmTags::fromStored($line->crmGhlTags));
        }

        $buyer = new BuyerPayload(
            email: strtolower((string)$order->email),
            orderReference: (string)$order->reference,
            amountTotal: (int)$order->amountTotal,
            currency: strtoupper((string)$order->currency),
            productTitles: $titles,
            marketingOptIn: $marketingOptIn,
            stripeCustomerId: $order->stripeCustomerId,
            crmGhlTags: $crmGhlTags,
        );

        foreach ($this->adapters() as $adapter) {
            try {
                $adapter->sync($buyer);
            } catch (Throwable $e) {
                Craft::error($adapter->name() . ' sync failed: ' . $e->getMessage(), __METHOD__);
                Plugin::getInstance()->mailer->queueAdminAlert(
                    $adapter->name() . ' sync failed for ' . $order->reference,
                    $e->getMessage(),
                    (int)$order->id,
                );
            }
        }
    }

    public function shouldSync(bool $marketingOptIn): bool
    {
        $settings = Plugin::getInstance()->getSettings();
        if (!$settings->crmBrevoEnabled && !$settings->crmGhlEnabled) {
            return false;
        }
        if (
            $settings->crmCollectMarketingConsent
            && $settings->crmRequireMarketingConsent
            && !$marketingOptIn
        ) {
            return false;
        }

        return true;
    }

    /** @return list<CrmAdapterInterface> */
    public function adapters(): array
    {
        $settings = Plugin::getInstance()->getSettings();
        $adapters = [];

        if ($settings->crmBrevoEnabled) {
            $key = $settings->parsedCrmBrevoApiKey();
            if ($key !== null) {
                $adapters[] = new BrevoAdapter($key, $settings->crmBrevoListIdList());
            }
        }

        if ($settings->crmGhlEnabled) {
            $token = $settings->parsedCrmGhlAccessToken();
            $location = trim((string)$settings->crmGhlLocationId);
            if ($token !== null && $location !== '') {
                $adapters[] = new GhlAdapter(
                    $token,
                    $location,
                    $settings->crmGhlTagList(),
                    (bool)$settings->crmGhlCreateOpportunity,
                    $settings->blankToNull($settings->crmGhlPipelineId),
                    $settings->blankToNull($settings->crmGhlPipelineStageId),
                );
            }
        }

        return $adapters;
    }
}
