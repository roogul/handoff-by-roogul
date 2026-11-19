<?php

declare(strict_types=1);

namespace roogul\handoff\crm;

interface CrmAdapterInterface
{
    public function name(): string;

    public function sync(BuyerPayload $buyer): void;
}
