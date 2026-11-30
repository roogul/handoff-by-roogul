<?php

declare(strict_types=1);

namespace roogul\handoff\jobs;

use Craft;
use craft\i18n\Translation;
use craft\queue\BaseJob;
use roogul\handoff\Plugin;

class SendAdEventsJob extends BaseJob
{
    /** Seconds to wait before attempt 2 and attempt 3. */
    private const BACKOFF = [300, 1800];

    public int $orderId = 0;
    public int $attempt = 1;

    public function execute($queue): void
    {
        $retry = Plugin::getInstance()->ads->sendOrder($this->orderId, $this->attempt);
        if (!$retry) {
            return;
        }

        $delay = self::BACKOFF[$this->attempt - 1] ?? 3600;
        Craft::$app->getQueue()->delay($delay)->push(new self([
            'orderId' => $this->orderId,
            'attempt' => $this->attempt + 1,
        ]));
    }

    protected function defaultDescription(): ?string
    {
        return Translation::prep('handoff-by-roogul', 'Send ad conversions');
    }
}
