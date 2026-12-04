<?php

declare(strict_types=1);

namespace roogul\handoff\stripe;

use Stripe\StripeClient;

final class SessionReader
{
    /** Stripe's maximum page size for list endpoints. */
    private const LINE_ITEM_PAGE_SIZE = 100;

    public function __construct(private readonly StripeClient $client)
    {
    }

    public function retrieve(string $sessionId): CheckoutSessionData
    {
        $session = $this->client->checkout->sessions->retrieve($sessionId, [
            'expand' => ['line_items'],
        ]);

        // An expanded list holds only the first page (10 items). Larger carts are read in full
        // so every paid line is fulfilled.
        $lines = null;
        if (($session->line_items->has_more ?? false) === true) {
            $lines = [];
            $page = $this->client->checkout->sessions->allLineItems($sessionId, [
                'limit' => self::LINE_ITEM_PAGE_SIZE,
            ]);
            foreach ($page->autoPagingIterator() as $item) {
                $lines[] = $item;
            }
        }

        return CheckoutSessionData::fromStripeObject($session, $lines);
    }
}
