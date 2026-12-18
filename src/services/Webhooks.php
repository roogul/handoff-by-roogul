<?php

declare(strict_types=1);

namespace roogul\handoff\services;

use Craft;
use craft\base\Component;
use craft\helpers\Db;
use DateTime;
use roogul\handoff\errors\WebhookBusyException;
use roogul\handoff\Plugin;
use roogul\handoff\records\WebhookEventRecord;
use roogul\handoff\stripe\MappedWebhook;
use roogul\handoff\stripe\SessionReader;
use roogul\handoff\stripe\StripeClientFactory;
use roogul\handoff\stripe\WebhookMapper;
use roogul\handoff\stripe\WebhookVerifier;
use Stripe\Exception\SignatureVerificationException;
use Throwable;
use yii\db\IntegrityException;
use yii\web\BadRequestHttpException;

class Webhooks extends Component
{
    /** Longer than PHP's max_execution_time plus the Stripe client's worst-case retries. */
    private const CLAIM_STALE_SECONDS = 300;

    public function handle(string $payload, ?string $signature): void
    {
        $secret = Plugin::getInstance()->getSettings()->parsedWebhookSecret();
        if ($secret === null || $signature === null || $signature === '') {
            throw new BadRequestHttpException('Invalid signature.');
        }

        try {
            $event = (new WebhookVerifier())->construct($payload, $signature, $secret);
        } catch (SignatureVerificationException | \UnexpectedValueException) {
            throw new BadRequestHttpException('Invalid signature.');
        }

        $mapped = (new WebhookMapper())->map($event);
        if ($this->alreadyProcessed($mapped->eventId)) {
            return;
        }

        $record = $this->claim($mapped);
        if ($record === null) {
            return;
        }

        try {
            $this->dispatch($mapped);
            $record->processedAt = Db::prepareDateForDb(new DateTime());
            $record->claimedAt = null;
            $record->error = null;
            $record->save(false);
        } catch (Throwable $e) {
            $firstFailure = $record->error === null || $record->error === '';
            $record->error = mb_substr($e->getMessage(), 0, 2000);
            $record->processedAt = null;
            // Release the claim so Stripe's next delivery can retry straight away.
            $record->claimedAt = null;
            $record->save(false);
            Craft::error($e->getMessage(), __METHOD__);
            if ($firstFailure) {
                Plugin::getInstance()->mailer->queueAdminAlert(
                    'Webhook failed: ' . $mapped->type,
                    $e->getMessage(),
                    null,
                );
            }
            throw $e;
        }
    }

    /**
     * Deletes processed webhook rows older than $days. Runs from Craft's garbage collection.
     * Stripe stops retrying an event after three days, so anything well past that is history.
     */
    public function prune(int $days = 90): int
    {
        $cutoff = Db::prepareDateForDb((new DateTime())->modify('-' . max(7, $days) . ' days'));

        return Db::delete(WebhookEventRecord::tableName(), [
            'and',
            ['<', 'dateCreated', $cutoff],
            ['not', ['processedAt' => null]],
        ]);
    }

    private function alreadyProcessed(string $eventId): bool
    {
        $row = WebhookEventRecord::findOne(['stripeEventId' => $eventId]);

        return $row !== null && $row->processedAt !== null && ($row->error === null || $row->error === '');
    }

    /**
     * Claims the event for this request. Returns null when it has already been processed, and
     * throws WebhookBusyException when another request holds a fresh claim on it.
     *
     * The claim is a single conditional UPDATE, so two concurrent deliveries of one event can
     * never both dispatch it. A claim older than CLAIM_STALE_SECONDS is treated as abandoned
     * (for example a PHP worker killed mid-request) and can be taken over.
     */
    private function claim(MappedWebhook $mapped): ?WebhookEventRecord
    {
        $now = new DateTime();
        $record = new WebhookEventRecord();
        $record->stripeEventId = $mapped->eventId;
        $record->type = $mapped->type;
        $record->claimedAt = Db::prepareDateForDb($now);
        try {
            $record->save(false);
            return $record;
        } catch (IntegrityException) {
            // The row exists already: a retry, or a concurrent duplicate delivery.
        }

        $stale = Db::prepareDateForDb((clone $now)->modify('-' . self::CLAIM_STALE_SECONDS . ' seconds'));
        $claimed = Craft::$app->getDb()->createCommand()->update(
            WebhookEventRecord::tableName(),
            ['claimedAt' => Db::prepareDateForDb($now), 'type' => $mapped->type],
            [
                'and',
                ['stripeEventId' => $mapped->eventId],
                ['processedAt' => null],
                ['or', ['claimedAt' => null], ['<', 'claimedAt', $stale]],
            ],
        )->execute();

        $existing = WebhookEventRecord::findOne(['stripeEventId' => $mapped->eventId]);
        if ($claimed === 1 && $existing !== null) {
            return $existing;
        }
        if ($existing !== null && $existing->processedAt !== null) {
            return null;
        }

        throw new WebhookBusyException('Stripe event ' . $mapped->eventId . ' is being processed by another request.');
    }

    private function dispatch(MappedWebhook $mapped): void
    {
        $orders = Plugin::getInstance()->orders;
        switch ($mapped->action) {
            case MappedWebhook::FULFIL:
                if ($mapped->sessionId === null) {
                    return;
                }
                $secret = Plugin::getInstance()->getSettings()->parsedSecretKey();
                if ($secret === null) {
                    throw new \RuntimeException('Stripe secret key is not configured.');
                }
                $session = (new SessionReader((new StripeClientFactory())->make($secret)))->retrieve($mapped->sessionId);
                $orders->fulfil($session);
                return;
            case MappedWebhook::LOG:
                Craft::warning('Async payment failed for session ' . ($mapped->sessionId ?? 'unknown') . '.', __METHOD__);
                return;
            case MappedWebhook::ABANDONED:
                if ($mapped->sessionId === null) {
                    return;
                }
                $secret = Plugin::getInstance()->getSettings()->parsedSecretKey();
                if ($secret === null) {
                    throw new \RuntimeException('Stripe secret key is not configured.');
                }
                $session = (new SessionReader((new StripeClientFactory())->make($secret)))->retrieve($mapped->sessionId);
                Plugin::getInstance()->crm->queueAbandonedCheckout($session);
                return;
            case MappedWebhook::REFUND:
                $orders->applyRefund(
                    $mapped->paymentIntentId,
                    (int)$mapped->amount,
                    (int)$mapped->amountRefunded,
                );
                return;
            case MappedWebhook::DISPUTE:
                $orders->applyDispute($mapped->paymentIntentId);
                return;
            default:
                return;
        }
    }
}
