<?php

declare(strict_types=1);

namespace roogul\handoff\jobs;

use Craft;
use craft\i18n\Translation;
use craft\queue\BaseJob;
use roogul\handoff\Plugin;
use Throwable;

class SendOrderEmailJob extends BaseJob
{
    public int $orderId = 0;
    public bool $resend = false;
    /** When true, rotate bearer tokens before sending. Public resend keeps this false. */
    public bool $rotate = true;

    public function execute($queue): void
    {
        try {
            Plugin::getInstance()->mailer->deliverOrderEmail($this->orderId, $this->resend, $this->rotate);
        } catch (Throwable $e) {
            if (!$this->resend) {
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
            }
            throw $e;
        }
    }

    protected function defaultDescription(): ?string
    {
        return Translation::prep('handoff-by-roogul', 'Send download email');
    }
}
