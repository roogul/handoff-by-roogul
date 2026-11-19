<?php

declare(strict_types=1);

namespace roogul\handoff\errors;

class NotPurchasableException extends \RuntimeException
{
    public function __construct(string $message, public readonly ?string $redirectUrl = null)
    {
        parent::__construct($message);
    }
}
