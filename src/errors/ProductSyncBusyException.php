<?php

declare(strict_types=1);

namespace roogul\handoff\errors;

/**
 * Another sync of the same product is running. Two syncs that read the same stored state would
 * each replace its Stripe Prices, and the later save would overwrite the earlier one's IDs.
 */
final class ProductSyncBusyException extends \RuntimeException
{
}
