<?php

declare(strict_types=1);

namespace roogul\handoff\events;

use craft\events\CancelableEvent;
use roogul\handoff\elements\Order;

class OrderFulfilledEvent extends CancelableEvent
{
    public Order $order;
    public bool $marketingOptIn = false;
}
