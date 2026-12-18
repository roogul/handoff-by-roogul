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
use roogul\handoff\domain\DbRetry;
use roogul\handoff\domain\GhlAccounts;
use roogul\handoff\domain\OrderEffects;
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
use roogul\handoff\records\OrderRecord;
use roogul\handoff\stripe\CheckoutSessionData;
use Throwable;
use yii\db\Exception as DbException;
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
        if (!$session->isSettled()) {
            Craft::info('Session ' . $session->id . ' is not paid (' . $session->paymentStatus . ').', __METHOD__);
            return null;
        }

        $existing = $this->findBySessionId($session->id);
        if ($existing) {
            // A Stripe retry after the order committed but its follow-up work failed to queue.
            $this->runPendingEffects($existing);
            return $existing;
        }

        if (Plugin::getInstance()->getSettings()->orderReferenceFormat === Reference::FORMAT_INCREMENTING) {
            // Create the sequence row in autocommit, so the fulfilment transaction only ever
            // takes a row lock on an existing row (no gap-lock deadlock on first use).
            $this->ensureSequenceRow();
        }

        // Concurrent fulfilments can deadlock inside Craft's element tables under load. The
        // transaction is rolled back in full, so running it again is safe. Only the transaction
        // is retried: emails, alerts, CRM and ads are queued after it has committed, from the
        // list of owed work it stored with the order.
        for ($attempt = 1; ; $attempt++) {
            try {
                $order = $this->fulfilOnce($session);
                break;
            } catch (DbException $e) {
                if ($attempt >= DbRetry::MAX_ATTEMPTS || !DbRetry::isTransient($e->errorInfo)) {
                    throw $e;
                }
                Craft::warning('Retrying fulfilment of ' . $session->id . ' after a transient database error: ' . $e->getMessage(), __METHOD__);
                usleep(DbRetry::backoffMicros($attempt));
            }
        }

        $this->runPendingEffects($order);

        return $order;
    }

    private function fulfilOnce(CheckoutSessionData $session): Order
    {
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
            // Every Stripe line carries one Craft entry ID in metadata. A shortfall means some
            // paid lines could not be read, so the order is flagged for a person to check.
            $lineMismatch = !$session->linesComplete
                || ($session->lines !== [] && $session->entryIds !== [] && count($session->lines) !== count($session->entryIds));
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
            if ($lineMismatch && !$order->needsReview) {
                $order->needsReview = true;
                $order->reviewReason = 'line_mismatch';
            }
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
                    $item['crmGhlAccountIds'],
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
            } elseif ($lineMismatch) {
                $alert = OrderEffects::LINE_MISMATCH;
            }

            // Stored with the order, so the work is owed even if queueing it fails after commit.
            Db::update(OrderRecord::tableName(), [
                'pendingEffects' => OrderEffects::encode(OrderEffects::owed($deliver, $alert, count($session->entryIds), count($session->lines))),
            ], ['id' => (int)$order->id], [], false);

            $transaction->commit();
        } catch (Throwable $e) {
            $transaction->rollBack();
            $existing = $this->findBySessionId($session->id);
            if ($existing) {
                return $existing;
            }
            throw $e;
        }

        return $order;
    }

    /**
     * Queues the follow-up work an order still owes: the delivery email, an admin alert, the
     * CRM event and sync, and ad conversions. Each item is removed from the order once queued.
     * A crash between queueing and removing can repeat one item on the next retry; a repeated
     * delivery email reuses the links already issued (Mailer::deliverOrderEmail()). On a
     * replay, items that no longer apply (the links were resent, the order was refunded or
     * disputed) are dropped instead of run.
     *
     * Throws if anything is still owed afterwards. The webhook handler records the error and
     * answers 500, and Stripe's retry comes back here to finish the rest. A listener on
     * Crm::EVENT_AFTER_FULFIL that throws is logged, not retried.
     */
    private function runPendingEffects(Order $order): void
    {
        $orderId = (int)$order->id;
        if ($orderId < 1 || OrderEffects::decode($this->storedEffects($orderId)) === []) {
            return;
        }

        // Two deliveries for one session (for example completed and async_payment_succeeded)
        // could otherwise both queue the same email.
        $mutex = Craft::$app->getMutex();
        $lock = 'handoff-by-roogul:order-effects:' . $orderId;
        if (!$mutex->acquire($lock, 10)) {
            throw new \RuntimeException('Order ' . $order->reference . ': follow-up work is being queued by another request.');
        }
        try {
            $owed = OrderEffects::decode($this->storedEffects($orderId));
            // Fresh state: on a replay, the order may have been resent, refunded or disputed since.
            $current = Order::find()->id($orderId)->status(null)->one() ?? $order;
            $linksIssued = $current->accessTokenCipher !== null && $current->accessTokenCipher !== '';
            $withdrawn = $current->orderStatus === 'refunded' || $current->disputedAt !== null;
            $accessRevoked = in_array(OrderEffects::EMAIL, $owed, true) && $this->accessRevoked($orderId);
            $error = null;
            foreach ($owed as $effect) {
                try {
                    $obsolete = OrderEffects::obsolete($effect, $linksIssued, $withdrawn, $accessRevoked);
                    // Listeners run at most once, as before: the item is cleared before they're called.
                    $clearFirst = $obsolete || $effect === OrderEffects::CRM_EVENT;
                    if ($clearFirst) {
                        $owed = $this->clearEffect($orderId, $owed, $effect);
                    }
                    if (!$obsolete) {
                        $this->runEffect($current, $effect);
                    }
                    if (!$clearFirst) {
                        $owed = $this->clearEffect($orderId, $owed, $effect);
                    }
                } catch (Throwable $e) {
                    // Carry on with the others: a failed email push mustn't hold back the CRM.
                    // Only a failure that left its item owed is reported on the webhook; a
                    // listener's exception (its item already cleared) is just logged here.
                    if (in_array($effect, $owed, true)) {
                        $error ??= $e;
                    }
                    Craft::error('Order ' . $order->reference . ': could not queue ' . $effect . ': ' . $e->getMessage(), __METHOD__);
                }
            }
            // A failure that left nothing owed came from a listener (run at most once) and is
            // logged above. Failing the webhook would only bring back a retry with nothing to do.
            if ($error !== null && $owed !== []) {
                throw new \RuntimeException(
                    'Order ' . $order->reference . ' was created, but queueing ' . implode(', ', $owed) . ' failed: '
                        . rtrim($error->getMessage(), '. ') . '. The next delivery of this webhook will try again.',
                    0,
                    $error,
                );
            }
        } finally {
            try {
                $mutex->release($lock);
            } catch (Throwable) {
                // Released when the connection closes at the end of the request.
            }
        }
    }

    /**
     * Removes one item from the order's owed list.
     *
     * @param list<string> $owed
     * @return list<string>
     */
    private function clearEffect(int $orderId, array $owed, string $effect): array
    {
        $owed = OrderEffects::without($owed, $effect);
        Db::update(OrderRecord::tableName(), [
            'pendingEffects' => OrderEffects::encode($owed),
        ], ['id' => $orderId], [], false);

        return $owed;
    }

    /** Every download on the order was revoked, and it has no session line to email about. */
    private function accessRevoked(int $orderId): bool
    {
        $grants = Plugin::getInstance()->downloads->grantsForOrder($orderId);
        if ($grants === [] || in_array(null, array_column($grants, 'revokedAt'), true)) {
            return false;
        }
        foreach (OrderLineRecord::find()->select(['deliveryKind'])->where(['orderId' => $orderId])->column() as $kind) {
            if (ProductKind::normalise($kind) === ProductKind::SESSION) {
                return false;
            }
        }

        return true;
    }

    private function storedEffects(int $orderId): mixed
    {
        return OrderRecord::find()->select(['pendingEffects'])->where(['id' => $orderId])->scalar();
    }

    private function runEffect(Order $order, string $effect): void
    {
        $plugin = Plugin::getInstance();
        if ($effect === OrderEffects::EMAIL) {
            $plugin->mailer->queueOrderEmail((int)$order->id, false);
            return;
        }
        if ($effect === OrderEffects::CRM_EVENT) {
            $plugin->crm->fireAfterFulfil($order);
            return;
        }
        if ($effect === OrderEffects::CRM) {
            $plugin->crm->queueSync($order);
            return;
        }
        if ($effect === OrderEffects::ADS) {
            $plugin->ads->queueAfterFulfil($order);
            return;
        }

        $alert = OrderEffects::alert($effect);
        if ($alert === null) {
            return;
        }
        if ($alert['reason'] === OrderEffects::LINE_MISMATCH) {
            $plugin->mailer->queueAdminAlert(
                'Order ' . $order->reference . ' needs review',
                'Stripe reported ' . $alert['purchased'] . ' purchased item(s) but only ' . $alert['matched']
                    . ' line item(s) could be matched. The matched items were delivered. Check the order in Stripe and deliver anything missing.',
                (int)$order->id,
            );
            return;
        }
        $plugin->mailer->queueAdminAlert(
            'Order ' . $order->reference . ' needs review',
            'Fulfilment was held back (' . $alert['reason'] . '). Payment was captured in Stripe. No download links were issued.',
            (int)$order->id,
        );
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
        // Both buckets are checked and counted together, so a blocked IP never burns the
        // email's quota and concurrent requests can't slip past either limit.
        return RateLimit::attempt([
            ['resend:email:' . hash('sha256', $email), 3, 3600],
            ['resend:ip:' . RateLimit::clientKey(), 3, 3600],
        ]);
    }

    private function findByPaymentIntent(?string $paymentIntentId): ?Order
    {
        if ($paymentIntentId === null || $paymentIntentId === '') {
            return null;
        }

        return Order::find()->stripePaymentIntentId($paymentIntentId)->status(null)->one();
    }

    /**
     * @return list<array{entry: ?Entry, product: ?DigitalProduct, fileIds: list<int>, kind: string, note: ?string, crmGhlTags: list<string>, crmGhlAccountIds: list<string>, amount: ?int, title: string}>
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
                'crmGhlAccountIds' => $product instanceof DigitalProduct ? $product->crmGhlAccountIds : [],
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
                'crmGhlAccountIds' => $product instanceof DigitalProduct ? $product->crmGhlAccountIds : [],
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
        // Queue search indexing instead of writing the search index inside the fulfilment
        // transaction. Inline indexing (Craft's default for console requests) takes gap locks on
        // the searchindex table that deadlock concurrent fulfilments.
        $order->updateSearchIndexImmediately = false;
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
            // Cheap pre-check against the unique reference index, so collisions rarely reach the
            // exception path below.
            for ($probe = 0; $probe < 5 && $this->referenceTaken((string)$order->reference); $probe++) {
                $order->reference = $this->nextReference();
                $order->title = $order->reference;
            }
            try {
                if (!Craft::$app->getElements()->saveElement($order, false)) {
                    throw new \RuntimeException('Could not save order ' . $order->reference);
                }
                return;
            } catch (IntegrityException $e) {
                // Retry only when the driver names this reference as the duplicate. Anything else,
                // above all a duplicate Checkout Session (another request fulfilled it first), is
                // rethrown: fulfilOnce() returns the winner once this transaction has rolled back.
                if (!DbRetry::isDuplicateOf($e->errorInfo, (string)$order->reference)) {
                    throw $e;
                }
                // Craft rolled back its savepoint but left the element ID set, so reset it or the
                // retry would look for a row that no longer exists.
                $order->id = null;
                $order->uid = null;
                $order->siteSettingsId = null;
                $order->reference = $this->nextReference();
                $order->title = $order->reference;
            }
        }

        throw new \RuntimeException('Could not allocate an order reference.');
    }

    private function referenceTaken(string $reference): bool
    {
        return $reference !== '' && OrderRecord::find()->where(['reference' => $reference])->exists();
    }

    private function ensureSequenceRow(): void
    {
        $db = Craft::$app->getDb();
        $exists = (new \craft\db\Query())
            ->from('{{%shop_order_sequences}}')
            ->where(['handle' => 'default'])
            ->exists($db);
        if ($exists) {
            return;
        }
        $now = Db::prepareDateForDb(new DateTime());
        try {
            $db->createCommand()->insert('{{%shop_order_sequences}}', [
                'handle' => 'default',
                'lastNumber' => 0,
                'dateCreated' => $now,
                'dateUpdated' => $now,
                'uid' => StringHelper::UUID(),
            ])->execute();
        } catch (IntegrityException) {
            // Another request created it first.
        }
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

    /**
     * @param list<int> $fileIds
     * @param list<string> $crmGhlTags
     * @param list<string> $crmGhlAccountIds
     */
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
        array $crmGhlAccountIds = [],
    ): OrderLineRecord {
        $line = new OrderLineRecord();
        $line->orderId = (int)$order->id;
        $line->productEntryId = $entry?->id ? (int)$entry->id : null;
        $line->titleSnapshot = $title !== '' ? $title : 'Digital product';
        $line->priceSnapshot = $amount ?? $product?->price ?? 0;
        $line->fileAssetIds = json_encode(array_values($fileIds)) ?: '[]';
        $line->deliveryKind = ProductKind::normalise($kind);
        $line->deliveryNote = $note;
        // Snapshot CRM tags and GHL account targets at purchase so later edits don't change past orders.
        $line->crmGhlTags = json_encode(CrmTags::fromStored($crmGhlTags)) ?: '[]';
        $line->crmGhlAccountIds = json_encode(GhlAccounts::normaliseIds($crmGhlAccountIds)) ?: '[]';
        $line->save(false);

        return $line;
    }
}
