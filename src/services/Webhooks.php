<?php

declare(strict_types=1);

namespace roogul\handoff\services;

use Craft;
use craft\base\Component;
use craft\helpers\Db;
use DateTime;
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
            $record->error = null;
            $record->save(false);
        } catch (Throwable $e) {
            $firstFailure = $record->error === null || $record->error === '';
            $record->error = mb_substr($e->getMessage(), 0, 2000);
            $record->processedAt = null;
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

    private function alreadyProcessed(string $eventId): bool
    {
        $row = WebhookEventRecord::findOne(['stripeEventId' => $eventId]);

        return $row !== null && $row->processedAt !== null && ($row->error === null || $row->error === '');
    }

    private function claim(MappedWebhook $mapped): ?WebhookEventRecord
    {
        $existing = WebhookEventRecord::findOne(['stripeEventId' => $mapped->eventId]);
        if ($existing) {
            if ($existing->processedAt !== null && ($existing->error === null || $existing->error === '')) {
                return null;
            }
            $existing->type = $mapped->type;
            return $existing;
        }

        $record = new WebhookEventRecord();
        $record->stripeEventId = $mapped->eventId;
        $record->type = $mapped->type;
        try {
            $record->save(false);
        } catch (IntegrityException) {
            return null;
        }

        return $record;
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
