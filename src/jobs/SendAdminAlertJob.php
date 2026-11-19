<?php

declare(strict_types=1);

namespace roogul\handoff\jobs;

use craft\i18n\Translation;
use craft\queue\BaseJob;
use roogul\handoff\Plugin;

class SendAdminAlertJob extends BaseJob
{
    public string $subject = '';
    public string $message = '';
    public ?int $orderId = null;
    public string $kind = 'alert';

    public function execute($queue): void
    {
        Plugin::getInstance()->mailer->sendAdminAlert($this->subject, $this->message, $this->orderId, $this->kind);
    }

    protected function defaultDescription(): ?string
    {
        return Translation::prep('handoff-by-roogul', 'Send a shop admin alert');
    }
}
