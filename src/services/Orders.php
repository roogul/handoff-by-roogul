<?php

declare(strict_types=1);

namespace roogul\handoff\services;

use Craft;
use craft\base\Component;
use craft\elements\Asset;
use craft\elements\Entry;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use craft\helpers\UrlHelper;
use DateTime;
use DateTimeImmutable;
use roogul\handoff\domain\ConsentCopy;
use roogul\handoff\domain\ConsentDecision;
use roogul\handoff\domain\CrmTags;
use roogul\handoff\domain\ProductKind;
use roogul\handoff\domain\RateLimit;
use roogul\handoff\domain\Reference;
use roogul\handoff\domain\RefundPolicy;
use roogul\handoff\domain\Token;
use roogul\handoff\elements\Order;
use roogul\handoff\models\DigitalProduct;
use roogul\handoff\Plugin;
use roogul\handoff\records\ConsentVersionRecord;
use roogul\handoff\records\OrderLineRecord;
use roogul\handoff\stripe\CheckoutSessionData;
use Throwable;
use yii\db\IntegrityException;

class Orders extends Component
{
    public function findBySessionId(string $sessionId): ?Order
    {
        return Order::find()->stripeCheckoutSessionId($sessionId)->status(null)->one();
    }

    public function findByAccessToken(string $token): ?Order
    {
        return Order::find()->accessTokenHash(Token::hash($token))->status(null)->one();
    }

    public function resendForEmail(string $email, ?string $reference = null): void
    {
        $email = strtolower(trim($email));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return;
        }
        if (!$this->withinResendLimit($email)) {
            return;
        }
        $needle = $reference !== null ? ltrim(trim($reference), '#') : null;
        foreach ($this->findByEmail($email) as $order) {
            if ($needle !== null && $needle !== '' && strcasecmp((string)$order->reference, $needle) !== 0) {
                continue;
            }
            // Public resend reuses sealed links — does not rotate tokens.
            Plugin::getInstance()->mailer->queueOrderEmail((int)$order->id, true, false);
        }
    }

    /** @return list<Order> */
    public function findByEmail(string $email): array
    {
        return Order::find()
            ->email(strtolower(trim($email)))
            ->status(null)
            ->all();
    }

    public function fulfil(CheckoutSessionData $session): ?Order
    {
        if ($session->paymentStatus !== 'paid') {
            Craft::info('Session ' . $session->id . ' is not paid (' . $session->paymentStatus . ').', __METHOD__);
            return null;
        }

        $existing = $this->findBySessionId($session->id);
        if ($existing) {
            return $existing;
        }

        $db = Craft::$app->getDb();
        $transaction = $db->beginTransaction();
        $deliver = false;
        $alert = null;
        try {
            $existing = $this->findBySessionId($session->id);
            if ($existing) {
                $transaction->commit();
                return $existing;
            }

            $settings = Plugin::getInstance()->getSettings();
            $consent = ConsentDecision::fromStripeConsent($session->consent);
            $items = $this->resolveLineItems($session);
            $hasProduct = $items !== [];
            // A session is deliverable without files. A download needs at least one file.
            $hasDeliverable = false;
            foreach ($items as $item) {
                if ($item['kind'] === ProductKind::SESSION || $item['fileIds'] !== []) {
                    $hasDeliverable = true;
                    break;
                }
            }

            $reason = $consent->reason;
            $fulfilDownloads = $consent->fulfil;
            if ($fulfilDownloads && ($session->email === null || $session->email === '')) {
                $fulfilDownloads = false;
                $reason = 'email_missing';
            }
            if ($fulfilDownloads && !$hasProduct) {
                $fulfilDownloads = false;
                $reason = 'product_missing';
            }
            if ($fulfilDownloads && !$hasDeliverable) {
                $fulfilDownloads = false;
                $reason = 'files_missing';
            }

            if ($session->consentTextVersion === ConsentCopy::SESSION_VERSION) {
                $currentText = $settings->sessionConsentText;
            } elseif ($session->consentTextVersion === ConsentCopy::MIXED_VERSION) {
                $currentText = ConsentCopy::combine($settings->consentText, $settings->sessionConsentText);
            } else {
                $currentText = $settings->consentText;
            }
            $order = $this->newOrder($session, $consent, $reason, $currentText, $session->consentTextVersion);
            $order->marketingOptIn = $session->marketingOptIn;
            // Recorded now because the browser is long gone by the time ad events are sent.
            $order->adConsent = $session->adConsent;
            $order->adConsentAt = $session->adConsent && $session->adConsentAt !== null
                ? new DateTime('@' . $session->adConsentAt)
                : null;
            $this->saveOrder($order);

            foreach ($items as $item) {
                $line = $this->writeLine(
                    $order,
                    $item['entry'],
                    $item['product'],
                    $item['amount'],
                    $item['title'],
                    $item['fileIds'],
                    $item['kind'],
                    $item['note'],
                    $item['crmGhlTags'],
                );
                if ($fulfilDownloads && $item['product'] instanceof DigitalProduct && $item['fileIds'] !== []) {
                    Plugin::getInstance()->downloads->createGrantsForLine($line, $item['product'], $item['fileIds']);
                    $deliver = true;
                }
                if ($fulfilDownloads && $item['kind'] === ProductKind::SESSION) {
                    // No grants for a session. The confirmation email is what delivers it.
                    $deliver = true;
                }
            }

            if (!$fulfilDownloads) {
                $alert = $reason ?? 'review';
            }

            $transaction->commit();
        } catch (Throwable $e) {
            $transaction->rollBack();
            $existing = $this->findBySessionId($session->id);
            if ($existing) {
                return $existing;
            }
            throw $e;
        }

        if ($deliver) {
            Plugin::getInstance()->mailer->queueOrderEmail((int)$order->id, false);
        }
        if ($alert !== null) {
            Plugin::getInstance()->mailer->queueAdminAlert(
                'Order ' . $order->reference . ' needs review',
                'Fulfilment was held back (' . $alert . '). Payment was captured in Stripe. No download links were issued.',
                (int)$order->id,
            );
        }

        Plugin::getInstance()->crm->queueAfterFulfil($order);
        Plugin::getInstance()->ads->queueAfterFulfil($order);

        return $order;
    }

    public function applyRefund(?string $paymentIntentId, int $amount, int $amountRefunded): void
    {
        $order = $this->findByPaymentIntent($paymentIntentId);
        if ($order === null) {
            Craft::warning('Refund for an unknown payment intent.', __METHOD__);
            return;
        }

        $decision = (new RefundPolicy())->decide(
            $amount,
            $amountRefunded,
            Plugin::getInstance()->getSettings()->partialRefundBehavior,
        );
        $order->orderStatus = $decision->status;
        Craft::$app->getElements()->saveElement($order, false);
        if ($decision->revokeGrants) {
            Plugin::getInstance()->downloads->revokeOrder((int)$order->id);
        }
    }

    public function applyDispute(?string $paymentIntentId): void
    {
        $order = $this->findByPaymentIntent($paymentIntentId);
        if ($order === null) {
            Craft::warning('Dispute for an unknown payment intent.', __METHOD__);
            return;
        }

        $order->needsReview = true;
        $order->reviewReason = 'dispute';
        $order->disputedAt = new DateTime();
        Craft::$app->getElements()->saveElement($order, false);
        Plugin::getInstance()->downloads->revokeOrder((int)$order->id);
        Plugin::getInstance()->mailer->queueAdminAlert(
            'Dispute opened for ' . $order->reference,
            'A dispute was opened in Stripe. Downloads for this order have been revoked.',
            (int)$order->id,
        );
    }

    private function withinResendLimit(string $email): bool
    {
        $ip = (string)Craft::$app->getRequest()->getUserIP();
        $emailBucket = 'resend:email:' . hash('sha256', $email);
        $ipBucket = 'resend:ip:' . hash('sha256', $ip);
        // Peek both buckets first so a blocked IP does not burn the email quota.
        if (!RateLimit::remaining($emailBucket, 3) || !RateLimit::remaining($ipBucket, 3)) {
            return false;
        }
        RateLimit::hit($emailBucket, 3, 3600);
        RateLimit::hit($ipBucket, 3, 3600);

        return true;
    }

    private function findByPaymentIntent(?string $paymentIntentId): ?Order
    {
        if ($paymentIntentId === null || $paymentIntentId === '') {
            return null;
        }

        return Order::find()->stripePaymentIntentId($paymentIntentId)->status(null)->one();
    }

    /**
     * @return list<array{entry: ?Entry, product: ?DigitalProduct, fileIds: list<int>, kind: string, note: ?string, crmGhlTags: list<string>, amount: ?int, title: string}>
     */
    private function resolveLineItems(CheckoutSessionData $session): array
    {
        $ids = $session->entryIds !== []
            ? $session->entryIds
            : ($session->entryId ? [(int)$session->entryId] : []);
        $products = Plugin::getInstance()->products;

        if ($session->lines === []) {
            if ($ids === []) {
                return [];
            }
            $entry = $this->entryById((int)$ids[0], $session->siteId);
            $product = $entry ? $products->value($entry) : null;

            return [[
                'entry' => $entry,
                'product' => $product,
                'fileIds' => $product instanceof DigitalProduct ? $product->fileIds : [],
                'kind' => $product instanceof DigitalProduct ? $product->kind : ProductKind::DOWNLOAD,
                'note' => $product instanceof DigitalProduct ? $product->sessionNote : null,
                'crmGhlTags' => $product instanceof DigitalProduct ? $product->crmGhlTags : [],
                'amount' => $session->lineAmount ?? $product?->price,
                'title' => $entry?->title ?: ($session->lineDescription ?: 'Digital product'),
            ]];
        }

        $items = [];
        foreach ($session->lines as $index => $line) {
            $entryId = $ids[$index] ?? null;
            $entry = $entryId ? $this->entryById((int)$entryId, $session->siteId) : null;
            if ($line->priceId) {
                $matched = $this->entryForPrice($line->priceId, $ids, $session->siteId);
                if ($matched !== null) {
                    $entry = $matched;
                }
            }
            $product = $entry ? $products->value($entry) : null;
            $items[] = [
                'entry' => $entry,
                'product' => $product,
                'fileIds' => $product instanceof DigitalProduct ? $product->fileIds : [],
                'kind' => $product instanceof DigitalProduct ? $product->kind : ProductKind::DOWNLOAD,
                'note' => $product instanceof DigitalProduct ? $product->sessionNote : null,
                'crmGhlTags' => $product instanceof DigitalProduct ? $product->crmGhlTags : [],
                'amount' => $line->amount ?? $product?->price,
                'title' => $entry?->title ?: ($line->description ?: 'Digital product'),
            ];
        }

        return $items;
    }

    private function entryById(int $entryId, ?int $siteId): ?Entry
    {
        $query = Entry::find()->id($entryId)->status(null)->drafts(false)->revisions(false);
        if ($siteId) {
            $query->siteId($siteId);
        }
        $entry = $query->one();
        if ($entry) {
            return $entry;
        }

        return Entry::find()->id($entryId)->site('*')->status(null)->drafts(false)->revisions(false)->one();
    }

    /**
     * @param list<int> $entryIds
     */
    private function entryForPrice(string $priceId, array $entryIds, ?int $siteId): ?Entry
    {
        $products = Plugin::getInstance()->products;
        foreach ($entryIds as $entryId) {
            $entry = $this->entryById((int)$entryId, $siteId);
            if ($entry === null) {
                continue;
            }
            $product = $products->value($entry);
            if (!$product instanceof DigitalProduct) {
                continue;
            }
            if (
                $product->stripePriceId === $priceId
                || $product->stripeOfferPriceId === $priceId
                || $product->stripeSalePriceId === $priceId
            ) {
                return $entry;
            }
        }

        return null;
    }

    private function newOrder(CheckoutSessionData $session, ConsentDecision $consent, ?string $reason, string $currentText, ?string $version): Order
    {
        // Session checkouts carry the text 'session' rather than a numbered version.
        $settingsVersion = $version !== null && ctype_digit($version) ? (int)$version : null;
        $stored = $settingsVersion ? ConsentVersionRecord::findOne(['version' => $settingsVersion]) : null;
        $accepted = $consent->fulfil;
        $order = new Order();
        $order->siteId = Craft::$app->getSites()->getPrimarySite()->id;
        $order->reference = $this->nextReference();
        $order->title = $order->reference;
        $order->email = strtolower((string)$session->email);
        $order->stripeCheckoutSessionId = $session->id;
        $order->stripePaymentIntentId = $session->paymentIntentId;
        $order->stripeCustomerId = $session->customerId;
        $order->amountSubtotal = $session->amountSubtotal;
        $order->amountTax = $session->amountTax;
        $order->amountTotal = $session->amountTotal;
        $order->currency = $session->currency !== '' ? $session->currency : Plugin::getInstance()->getSettings()->currency;
        $order->orderStatus = 'paid';
        $order->purchaseSiteId = $session->siteId ?: (int)$order->siteId;
        $order->needsReview = !$accepted || $reason !== null;
        $order->reviewReason = $order->needsReview ? ($reason ?? 'review') : null;
        $snapshot = $stored !== null ? (string)$stored->text : $currentText;
        $order->consentText = $accepted ? $snapshot : null;
        $order->consentAcceptedAt = $accepted ? $this->consentTime($session) : null;
        $order->accessTokenHash = Token::hash(Token::generate());

        return $order;
    }

    private function consentTime(CheckoutSessionData $session): DateTime
    {
        if ($session->created) {
            return (new DateTime('@' . $session->created));
        }

        return new DateTime();
    }

    private function saveOrder(Order $order): void
    {
        for ($attempt = 0; $attempt < 5; $attempt++) {
            try {
                if (!Craft::$app->getElements()->saveElement($order, false)) {
                    throw new \RuntimeException('Could not save order ' . $order->reference);
                }
                return;
            } catch (IntegrityException $e) {
                $winner = $this->findBySessionId((string)$order->stripeCheckoutSessionId);
                if ($winner) {
                    throw $e;
                }
                $order->reference = $this->nextReference();
                $order->title = $order->reference;
            }
        }

        throw new \RuntimeException('Could not allocate an order reference.');
    }

    /**
     * Allocates the next order reference according to plugin settings.
     *
     * Must be called inside the fulfilment transaction so the sequence row lock
     * serialises concurrent webhooks cleanly.
     */
    private function nextReference(): string
    {
        $settings = Plugin::getInstance()->getSettings();
        $prefix = $settings->orderReferencePrefix;

        if ($settings->orderReferenceFormat !== Reference::FORMAT_INCREMENTING) {
            return Reference::generate($prefix);
        }

        $next = $this->nextSequenceNumber($settings->orderReferenceStart);

        return Reference::formatSequence($next, $prefix, $settings->orderReferencePadLength);
    }

    private function nextSequenceNumber(int $start): int
    {
        $db = Craft::$app->getDb();
        $handle = 'default';
        $now = Db::prepareDateForDb(new DateTime());

        $current = $db->createCommand(
            'SELECT [[lastNumber]] FROM {{%shop_order_sequences}} WHERE [[handle]] = :handle FOR UPDATE',
            [':handle' => $handle],
        )->queryScalar();

        if ($current === false) {
            try {
                $db->createCommand()->insert('{{%shop_order_sequences}}', [
                    'handle' => $handle,
                    'lastNumber' => 0,
                    'dateCreated' => $now,
                    'dateUpdated' => $now,
                    'uid' => StringHelper::UUID(),
                ])->execute();
            } catch (IntegrityException) {
                // Another transaction created the row first; lock and read it below.
            }
            $current = $db->createCommand(
                'SELECT [[lastNumber]] FROM {{%shop_order_sequences}} WHERE [[handle]] = :handle FOR UPDATE',
                [':handle' => $handle],
            )->queryScalar();
        }

        $next = max((int)$current + 1, max(1, $start));
        $db->createCommand()->update(
            '{{%shop_order_sequences}}',
            ['lastNumber' => $next, 'dateUpdated' => $now],
            ['handle' => $handle],
        )->execute();

        return $next;
    }

    /** @param list<int> $fileIds */
    private function writeLine(
        Order $order,
        ?Entry $entry,
        ?DigitalProduct $product,
        ?int $amount,
        string $title,
        array $fileIds,
        string $kind = ProductKind::DOWNLOAD,
        ?string $note = null,
        array $crmGhlTags = [],
    ): OrderLineRecord {
        $line = new OrderLineRecord();
        $line->orderId = (int)$order->id;
        $line->productEntryId = $entry?->id ? (int)$entry->id : null;
        $line->titleSnapshot = $title !== '' ? $title : 'Digital product';
        $line->priceSnapshot = $amount ?? $product?->price ?? 0;
        $line->fileAssetIds = json_encode(array_values($fileIds)) ?: '[]';
        $line->deliveryKind = ProductKind::normalise($kind);
        $line->deliveryNote = $note;
        // Snapshot the CRM tags at purchase so later product edits don't change past orders.
        $line->crmGhlTags = json_encode(CrmTags::fromStored($crmGhlTags)) ?: '[]';
        $line->save(false);

        return $line;
    }
}
