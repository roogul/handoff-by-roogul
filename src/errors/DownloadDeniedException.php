<?php

declare(strict_types=1);

namespace roogul\handoff\errors;

class DownloadDeniedException extends \RuntimeException
{
    public function __construct(
        public readonly string $reason,
        public readonly int $statusCode = 403,
    ) {
        parent::__construct($reason);
    }
}
