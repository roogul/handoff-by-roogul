<?php

declare(strict_types=1);

namespace roogul\handoff\services;

use Craft;
use craft\base\Component;
use craft\helpers\Db;
use craft\helpers\DateTimeHelper;
use craft\helpers\UrlHelper;
use DateTime;
use roogul\handoff\ads\AdHttp;
use roogul\handoff\ads\AdPlatformInterface;
use roogul\handoff\ads\AdSendResult;
use roogul\handoff\ads\Ga4Adapter;
use roogul\handoff\ads\MetaAdapter;
use roogul\handoff\domain\AdCheckoutContext;
use roogul\handoff\domain\AdPurchase;
use roogul\handoff\domain\AdTracking;
use roogul\handoff\domain\ConsentCookie;
use roogul\handoff\elements\Order;
use roogul\handoff\jobs\SendAdEventsJob;
use roogul\handoff\Plugin;
use roogul\handoff\records\AdContextRecord;
use roogul\handoff\records\AdEventRecord;
use roogul\handoff\records\OrderLineRecord;
use Throwable;

/**
 * Server-side purchase events for Meta and GA4.
 *
 * Nothing is sent unless the buyer's consent cookie granted the marketing category at checkout.
 * That decision is stored on the order, because the webhook that fulfils the order runs on the
 * server long after the browser has gone. Buyers who did not consent are skipped, and the skip
 * is logged.
 */
class Ads extends Component
{
    /** First attempt plus two retries. */
    public const MAX_ATTEMPTS = 3;

    /** Browser identifiers older than this are no use to either platform, so they are purged. */
    private const CONTEXT_TTL = '-7 days';

    /** @var list<string> Outcomes after which a platform is not tried again for an order. */
    private const FINAL = [AdSendResult::SENT, AdSendResult::FAILED, AdSendResult::SKIPPED];

    /**
     * Configured destinations, keyed by platform. Empty when no platform is switched on and complete.
     *
     * @return array<string, AdPlatformInterface>
     */
    public function adapters(): array
    {
        $settings = Plugin::getInstance()->getSettings();
        $adapters = [];

        if ($settings->adsMetaEnabled) {
            $token = $settings->parsedAdsMetaAccessToken();
            if ($token !== null && $settings->adsMetaPixelId !== '') {
                $adapters['meta'] = new MetaAdapter(
                    $settings->adsMetaPixelId,
                    $token,
                    $settings->blankToNull($settings->adsMetaTestEventCode),
                );
            }
        }

        if ($settings->adsGa4Enabled) {
            $secret = $settings->parsedAdsGa4ApiSecret();
            if ($secret !== null && $settings->adsGa4MeasurementId !== '') {
                $adapters['ga4'] = new Ga4Adapter(
                    $settings->adsGa4MeasurementId,
                    $secret,
                    $settings->adsGa4Region === 'eu',
                );
            }
        }

        return $adapters;
    }

    public function isEnabled(): bool
    {
        return $this->adapters() !== [];
    }

    /**
     * Reads the buyer's consent from the browser request that is starting checkout. When the
     * marketing category is granted, also captures the identifiers the platforms use to match
     * the purchase to an ad click.
     */
    public function contextForCheckout(): AdCheckoutContext
    {
        $request = Craft::$app->getRequest();
        if ($request->getIsConsoleRequest() || !$this->isEnabled()) {
            return AdCheckoutContext::denied();
        }

        [$cookieName, $category, $version] = $this->consentConfig();
        // Read $_COOKIE directly. Yii's cookie collection drops cookies that JavaScript set, because
        // they aren't signed, and the consent cookie is written by the browser.
        $state = ConsentCookie::read($_COOKIE[$cookieName] ?? null, $category, $version);
        if (!$state->granted) {
            return AdCheckoutContext::denied();
        }

        $settings = Plugin::getInstance()->getSettings();
        $tracking = AdTracking::fromCookies(
            $_COOKIE,
            $request->getUserIP(),
            $request->getUserAgent(),
            $request->getReferrer(),
            $settings->adsGa4Enabled ? $settings->adsGa4MeasurementId : null,
        );

        return new AdCheckoutContext(true, $state->decidedAt, $tracking);
    }

    /** Keeps the identifiers until the order is fulfilled and the events are sent. */
    public function rememberContext(string $sessionId, AdCheckoutContext $context): void
    {
        if (!$context->consent || $context->tracking === null || $sessionId === '') {
            return;
        }

        $this->purgeStaleContexts();
        $record = AdContextRecord::findOne(['stripeCheckoutSessionId' => $sessionId]) ?? new AdContextRecord();
        $record->stripeCheckoutSessionId = $sessionId;
        $record->payload = (string)json_encode($context->tracking->toArray());
        $record->save(false);
    }

    /** Called once for each newly fulfilled order. */
    public function queueAfterFulfil(Order $order): void
    {
        if (!$this->isEnabled()) {
            // Nothing will use the identifiers, so don't keep them.
            $this->forgetContext((string)$order->stripeCheckoutSessionId);
            return;
        }

        Craft::$app->getQueue()->push(new SendAdEventsJob(['orderId' => (int)$order->id]));
    }

    /**
     * Sends the purchase to each configured platform that has not finished for this order.
     *
     * @return bool True when something should be retried later.
     */
    public function sendOrder(int $orderId, int $attempt = 1): bool
    {
        $order = Order::find()->id($orderId)->status(null)->one();
        if (!$order instanceof Order) {
            return false;
        }

        $sessionId = (string)$order->stripeCheckoutSessionId;
        $adapters = $this->adapters();
        $finished = $this->finishedPlatforms((int)$order->id);
        $retry = false;
        $purchase = null;

        foreach ($adapters as $key => $adapter) {
            if (in_array($key, $finished, true)) {
                continue;
            }

            if (!$order->adConsent) {
                $this->record($order, $key, $attempt, AdSendResult::skipped('no_marketing_consent'));
                continue;
            }

            $purchase ??= $this->purchaseFor($order);

            try {
                $result = $adapter->send($purchase);
            } catch (Throwable $e) {
                $result = AdSendResult::retry(null, AdHttp::scrub($e->getMessage()));
            }
            if ($result->isRetry() && $attempt >= self::MAX_ATTEMPTS) {
                $result = $result->givingUp($attempt);
            }

            $this->record($order, $key, $attempt, $result);

            if ($result->isRetry()) {
                $retry = true;
            } elseif ($result->status === AdSendResult::FAILED) {
                $this->alertOnce($adapter, $order, (string)$result->detail);
            }
        }

        if (!$retry) {
            // Done with this order. The identifiers have served their purpose, so delete them.
            $this->forgetContext($sessionId);
        }

        return $retry;
    }

    /**
     * Audit trail for the order edit screen, oldest first.
     *
     * @return list<array{platform: string, status: string, attempt: int, httpStatus: ?int, detail: ?string, dateCreated: ?DateTime}>
     */
    public function eventsForOrder(int $orderId): array
    {
        $names = [];
        $rows = [];
        foreach (AdEventRecord::find()->where(['orderId' => $orderId])->orderBy(['id' => SORT_ASC])->all() as $record) {
            $key = (string)$record->platform;
            $names[$key] ??= match ($key) {
                'meta' => 'Meta',
                'ga4' => 'Google Analytics 4',
                default => $key,
            };
            $created = DateTimeHelper::toDateTime($record->dateCreated);
            $rows[] = [
                'platform' => $names[$key],
                'status' => (string)$record->status,
                'attempt' => (int)$record->attempt,
                'httpStatus' => $record->httpStatus !== null ? (int)$record->httpStatus : null,
                'detail' => $record->detail !== null ? (string)$record->detail : null,
                'dateCreated' => $created instanceof DateTime ? $created : null,
            ];
        }

        return $rows;
    }

    /** @return array{0: string, 1: string, 2: ?int} Cookie name, consent category and required consent version. */
    private function consentConfig(): array
    {
        $settings = Plugin::getInstance()->getSettings();
        $cookie = $settings->adsConsentCookieName;
        $version = null;

        // Follow Consent by ROOGUL when it is installed, so a version bump there that re-prompts
        // visitors also invalidates their old choices here.
        $consent = Craft::$app->getPlugins()->getPlugin('consent-by-roogul');
        $consentSettings = $consent?->getSettings();
        if ($consentSettings !== null) {
            if ($cookie === '' && isset($consentSettings->cookieName) && $consentSettings->cookieName !== '') {
                $cookie = (string)$consentSettings->cookieName;
            }
            if (isset($consentSettings->version)) {
                $version = (int)$consentSettings->version;
            }
        }

        return [$cookie !== '' ? $cookie : 'consent', $settings->adsConsentCategory, $version];
    }

    private function purchaseFor(Order $order): AdPurchase
    {
        $items = [];
        foreach (OrderLineRecord::find()->where(['orderId' => $order->id])->orderBy(['id' => SORT_ASC])->all() as $line) {
            $items[] = [
                'id' => $line->productEntryId !== null ? (string)$line->productEntryId : null,
                'name' => (string)$line->titleSnapshot,
                'amount' => (int)$line->priceSnapshot,
            ];
        }

        $row = AdContextRecord::findOne(['stripeCheckoutSessionId' => (string)$order->stripeCheckoutSessionId]);
        $decoded = $row !== null ? json_decode((string)$row->payload, true) : null;
        // Without the stored identifiers the event still goes out, with email only. The platforms
        // may skip it for lack of a user agent or GA client ID, and that is logged.
        $tracking = is_array($decoded) ? AdTracking::fromArray($decoded) : AdTracking::empty();

        $created = $order->dateCreated;

        return new AdPurchase(
            reference: (string)$order->reference,
            email: (string)$order->email,
            amountTotal: (int)$order->amountTotal,
            amountTax: (int)$order->amountTax,
            currency: (string)$order->currency,
            occurredAt: $created instanceof DateTime ? $created->getTimestamp() : time(),
            items: $items,
            tracking: $tracking,
            sourceUrl: $tracking->sourceUrl ?? UrlHelper::siteUrl(''),
        );
    }

    /** @return list<string> */
    private function finishedPlatforms(int $orderId): array
    {
        return array_values(array_unique(array_map(
            'strval',
            AdEventRecord::find()
                ->select(['platform'])
                ->where(['orderId' => $orderId, 'status' => self::FINAL])
                ->column(),
        )));
    }

    private function record(Order $order, string $platform, int $attempt, AdSendResult $result): void
    {
        $record = new AdEventRecord();
        $record->orderId = (int)$order->id;
        $record->platform = $platform;
        $record->eventName = 'purchase';
        $record->eventId = (string)$order->reference;
        $record->status = $result->status;
        $record->attempt = $attempt;
        $record->httpStatus = $result->httpStatus;
        $record->detail = $result->detail !== null ? AdHttp::scrub($result->detail) : null;
        $record->save(false);
    }

    private function forgetContext(string $sessionId): void
    {
        if ($sessionId !== '') {
            AdContextRecord::deleteAll(['stripeCheckoutSessionId' => $sessionId]);
        }
    }

    private function purgeStaleContexts(): void
    {
        AdContextRecord::deleteAll(['<', 'dateCreated', Db::prepareDateForDb(new DateTime(self::CONTEXT_TTL))]);
    }

    /**
     * One alert per platform every six hours. A wrong token fails every order, and one email is enough.
     */
    private function alertOnce(AdPlatformInterface $adapter, Order $order, string $detail): void
    {
        if (!Craft::$app->getCache()->add('handoff-by-roogul:ads-alert:' . $adapter->key(), 1, 21600)) {
            return;
        }

        Plugin::getInstance()->mailer->queueAdminAlert(
            $adapter->name() . ' conversion failed for ' . $order->reference,
            'The ' . $adapter->name() . ' purchase event could not be sent: ' . $detail
            . ' Check the credentials under Handoff, Settings, Ads. Further failures in the next six hours will not email again.',
            (int)$order->id,
        );
    }
}
