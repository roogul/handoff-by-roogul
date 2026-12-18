<?php

declare(strict_types=1);

namespace roogul\handoff\services;

use Craft;
use craft\base\Component;
use craft\elements\Entry;
use craft\helpers\App;
use roogul\handoff\crm\BrevoAdapter;
use roogul\handoff\crm\BuyerPayload;
use roogul\handoff\crm\CrmAdapterInterface;
use roogul\handoff\crm\GhlAdapter;
use roogul\handoff\domain\CrmTags;
use roogul\handoff\domain\GhlAccounts;
use roogul\handoff\elements\Order;
use roogul\handoff\events\OrderFulfilledEvent;
use roogul\handoff\jobs\SyncAbandonedCheckoutJob;
use roogul\handoff\jobs\SyncCrmJob;
use roogul\handoff\Plugin;
use roogul\handoff\records\OrderLineRecord;
use roogul\handoff\stripe\CheckoutSessionData;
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
        /** @var list<array{tags: list<string>, accountIds: list<string>}> $lineTargets */
        $lineTargets = [];
        foreach (OrderLineRecord::find()->where(['orderId' => $order->id])->all() as $line) {
            $titles[] = (string)$line->titleSnapshot;
            $lineTargets[] = [
                'tags' => CrmTags::fromStored($line->crmGhlTags),
                'accountIds' => GhlAccounts::normaliseIds($line->crmGhlAccountIds ?? null),
            ];
        }

        foreach ($this->adapters($lineTargets) as $item) {
            [$adapter, $lineTags] = $item;
            $buyer = new BuyerPayload(
                email: strtolower((string)$order->email),
                orderReference: (string)$order->reference,
                amountTotal: (int)$order->amountTotal,
                currency: strtoupper((string)$order->currency),
                productTitles: $titles,
                marketingOptIn: $marketingOptIn,
                stripeCustomerId: $order->stripeCustomerId,
                crmGhlTags: $lineTags,
            );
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

    /**
     * Queues a GoHighLevel upsert + abandoned tags when a Checkout Session expires.
     * No-ops when abandoned recovery is off, GHL is off, or there is no email on the session.
     */
    public function queueAbandonedCheckout(CheckoutSessionData $session): void
    {
        $settings = Plugin::getInstance()->getSettings();
        if (!$settings->abandonedCheckoutEnabled || !$settings->crmGhlEnabled) {
            return;
        }
        $email = $session->email;
        if ($email === null || $email === '') {
            return;
        }
        if (!$this->shouldSyncAbandoned($session->marketingOptIn)) {
            return;
        }

        Craft::$app->getQueue()->push(new SyncAbandonedCheckoutJob([
            'email' => $email,
            'stripeCheckoutSessionId' => $session->id,
            'amountTotal' => $session->amountTotal,
            'currency' => $session->currency !== '' ? $session->currency : $settings->currency,
            'productTitles' => $this->titlesForEntryIds($session->entryIds),
            'marketingOptIn' => $session->marketingOptIn,
            'tags' => $settings->abandonedCheckoutGhlTagList(),
        ]));
    }

    /**
     * @param list<string> $productTitles
     * @param list<string> $tags
     */
    public function syncAbandonedCheckout(
        string $email,
        string $stripeCheckoutSessionId,
        int $amountTotal,
        string $currency,
        array $productTitles,
        bool $marketingOptIn,
        array $tags,
    ): void {
        $settings = Plugin::getInstance()->getSettings();
        if (!$settings->abandonedCheckoutEnabled || !$settings->crmGhlEnabled) {
            return;
        }
        if (!$this->shouldSyncAbandoned($marketingOptIn)) {
            return;
        }

        $email = strtolower(trim($email));
        if ($email === '') {
            return;
        }

        foreach ($this->abandonedGhlAdapters() as $adapter) {
            $buyer = new BuyerPayload(
                email: $email,
                orderReference: 'abandoned:' . $stripeCheckoutSessionId,
                amountTotal: $amountTotal,
                currency: strtoupper($currency),
                productTitles: $productTitles,
                marketingOptIn: $marketingOptIn,
                stripeCustomerId: null,
                crmGhlTags: $tags,
            );
            try {
                $adapter->sync($buyer);
            } catch (Throwable $e) {
                Craft::error($adapter->name() . ' abandoned checkout sync failed: ' . $e->getMessage(), __METHOD__);
                Plugin::getInstance()->mailer->queueAdminAlert(
                    $adapter->name() . ' abandoned checkout sync failed',
                    $e->getMessage() . "\n" . $email . "\n" . $stripeCheckoutSessionId,
                    null,
                );
            }
        }
    }

    public function shouldSyncAbandoned(bool $marketingOptIn): bool
    {
        $settings = Plugin::getInstance()->getSettings();
        if (!$settings->abandonedCheckoutEnabled || !$settings->crmGhlEnabled) {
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

    /** @return list<GhlAdapter> */
    private function abandonedGhlAdapters(): array
    {
        $settings = Plugin::getInstance()->getSettings();
        $adapters = [];
        foreach ($settings->ghlAccounts() as $account) {
            $parsed = $this->parseEnv((string)$account['accessToken']);
            $location = trim((string)$account['locationId']);
            if ($parsed === null || $location === '') {
                continue;
            }
            // Abandoned recovery: contact + abandoned tags only — never open a purchase opportunity.
            $adapters[] = new GhlAdapter(
                $parsed,
                $location,
                [],
                false,
                null,
                null,
                (string)$account['label'],
            );
        }

        return $adapters;
    }

    /**
     * @param list<int> $entryIds
     * @return list<string>
     */
    private function titlesForEntryIds(array $entryIds): array
    {
        if ($entryIds === []) {
            return [];
        }
        $titles = [];
        foreach (Entry::find()->id($entryIds)->status(null)->all() as $entry) {
            $titles[] = (string)$entry->title;
        }

        return $titles;
    }

    /**
     * @param list<array{tags: list<string>, accountIds: list<string>}> $lineTargets
     * @return list<array{0: CrmAdapterInterface, 1: list<string>}>
     */
    public function adapters(array $lineTargets = []): array
    {
        $settings = Plugin::getInstance()->getSettings();
        $adapters = [];

        if ($settings->crmBrevoEnabled) {
            $key = $settings->parsedCrmBrevoApiKey();
            if ($key !== null) {
                $adapters[] = [new BrevoAdapter($key, $settings->crmBrevoListIdList()), []];
            }
        }

        if ($settings->crmGhlEnabled) {
            foreach ($settings->ghlAccounts() as $account) {
                $parsed = $this->parseEnv((string)$account['accessToken']);
                $location = trim((string)$account['locationId']);
                if ($parsed === null || $location === '') {
                    continue;
                }

                $lineTags = [];
                $include = $lineTargets === [];
                foreach ($lineTargets as $line) {
                    if (GhlAccounts::targetsAccount($line['accountIds'], (string)$account['id'])) {
                        $include = true;
                        $lineTags = CrmTags::merge($lineTags, $line['tags']);
                    }
                }
                if (!$include) {
                    continue;
                }

                $adapters[] = [
                    new GhlAdapter(
                        $parsed,
                        $location,
                        GhlAccounts::tagList((string)$account['tags']),
                        (bool)$account['createOpportunity'],
                        $settings->blankToNull((string)$account['pipelineId']),
                        $settings->blankToNull((string)$account['pipelineStageId']),
                        (string)$account['label'],
                    ),
                    $lineTags,
                ];
            }
        }

        return $adapters;
    }

    private function parseEnv(string $reference): ?string
    {
        $parsed = App::parseEnv($reference);

        return is_string($parsed) && $parsed !== '' ? $parsed : null;
    }
}
