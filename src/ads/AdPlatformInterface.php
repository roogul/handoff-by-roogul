<?php

declare(strict_types=1);

namespace roogul\handoff\ads;

use roogul\handoff\domain\AdPurchase;

/**
 * A server-side conversion destination. Implementations only ever receive purchases from
 * buyers who consented to marketing. The caller checks that, not the adapter.
 */
interface AdPlatformInterface
{
    /** Stable key stored in the audit log, for example "meta". */
    public function key(): string;

    public function name(): string;

    public function send(AdPurchase $purchase): AdSendResult;
}
