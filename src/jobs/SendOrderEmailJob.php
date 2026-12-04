<?php

declare(strict_types=1);

namespace roogul\handoff\jobs;

use Craft;
use craft\helpers\Queue as QueueHelper;
use craft\i18n\Translation;
use craft\queue\BaseJob;
use roogul\handoff\Plugin;
use Throwable;

class SendOrderEmailJob extends BaseJob
{
    /** Attempts in total, including the first. */
    public const MAX_ATTEMPTS = 4;

    /**
     * Seconds to wait before attempts 2, 3 and 4. Covers brief SMTP outages and provider
     * throttling. At most 900 s, the longest delay an SQS-backed proxy queue accepts.
     */
    public const BACKOFF = [60, 300, 900];

    public int $orderId = 0;
    public bool $resend = false;
    /** When true, rotate bearer tokens before sending. Public resend keeps this false. */
    public bool $rotate = true;
    public int $attempt = 1;

    public function execute($queue): void
    {
        $linksIssued = false;
        try {
            Plugin::getInstance()->mailer->deliverOrderEmail($this->orderId, $this->resend, $this->rotate, $linksIssued);
        } catch (Throwable $e) {
            if ($this->attempt < self::MAX_ATTEMPTS && $this->queueRetry($e, $linksIssued)) {
                return;
            }
            if (!$this->resend) {
                try {
                    Plugin::getInstance()->mailer->queueAdminAlert(
                        Craft::t('handoff-by-roogul', 'Delivery failed for order {id}', ['id' => $this->orderId]),
                        Craft::t(
                            'handoff-by-roogul',
                            'We couldn’t send the delivery email for order #{id}. The customer hasn’t received their download link yet. {error}',
                            ['id' => $this->orderId, 'error' => $e->getMessage()],
                        ),
                        $this->orderId > 0 ? $this->orderId : null,
                        'delivery-failed',
                    );
                } catch (Throwable $alertError) {
                    Craft::error('Could not queue the delivery-failed alert for order ' . $this->orderId . ': ' . $alertError->getMessage(), __METHOD__);
                }
            }
            throw $e;
        }
    }

    /**
     * The retry that follows a failed attempt: same order, next attempt number.
     */
    public function nextAttempt(bool $linksIssued): self
    {
        return new self([
            'orderId' => $this->orderId,
            'resend' => $this->resend,
            'rotate' => self::retryRotates($this->rotate, $linksIssued),
            'attempt' => $this->attempt + 1,
        ]);
    }

    /**
     * Whether the retry should rotate tokens. Once links were issued it reuses them, because
     * rotating again would kill the links in a message that may in fact have been delivered.
     * A failed rotation rolled back in full (Downloads::issueLinks()), so it is tried again.
     */
    public static function retryRotates(bool $rotate, bool $linksIssued): bool
    {
        return $rotate && !$linksIssued;
    }

    /** Seconds to wait before the attempt after $attempt. */
    public static function retryDelay(int $attempt): int
    {
        return self::BACKOFF[$attempt - 1] ?? self::BACKOFF[array_key_last(self::BACKOFF)];
    }

    private function queueRetry(Throwable $e, bool $linksIssued): bool
    {
        try {
            QueueHelper::push($this->nextAttempt($linksIssued), null, self::retryDelay($this->attempt));
        } catch (Throwable $pushError) {
            // Fall through to the final-failure path so the admins still hear about it.
            Craft::error('Could not queue a retry of the delivery email for order ' . $this->orderId . ': ' . $pushError->getMessage(), __METHOD__);
            return false;
        }
        Craft::warning(
            'Delivery email for order ' . $this->orderId . ' failed on attempt ' . $this->attempt . ', retrying: ' . $e->getMessage(),
            __METHOD__,
        );

        return true;
    }

    protected function defaultDescription(): ?string
    {
        return Translation::prep('handoff-by-roogul', 'Send download email');
    }
}
