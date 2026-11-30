<?php

declare(strict_types=1);

namespace roogul\handoff\domain;

/**
 * Whether a buyer had granted a consent category, and when they made that choice.
 */
final class ConsentState
{
    public function __construct(
        public readonly bool $granted,
        /** Unix seconds from the consent cookie, when known. */
        public readonly ?int $decidedAt = null,
    ) {
    }

    public static function denied(): self
    {
        return new self(false);
    }
}
