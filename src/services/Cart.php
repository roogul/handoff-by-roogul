<?php

declare(strict_types=1);

namespace roogul\handoff\services;

use Craft;
use craft\base\Component;
use craft\elements\Entry;
use roogul\handoff\domain\CartRules;
use roogul\handoff\domain\Money;
use roogul\handoff\domain\OfferSelection;
use roogul\handoff\domain\ProductKind;
use roogul\handoff\Plugin;

/**
 * A per-browser cart, held in the Craft session. There are no customer accounts, so nothing
 * is stored in the database and nothing follows the buyer to another device.
 *
 * Stripe stays the source of truth for money. This service only decides which entries go into
 * a Checkout Session and which are removed after a purchase.
 */
class Cart extends Component
{
    private const SESSION_KEY = 'handoff-by-roogul:cart';
    private const PENDING_KEY = 'handoff-by-roogul:cart-pending';

    /** @return list<int> */
    public function ids(): array
    {
        $stored = Craft::$app->getSession()->get(self::SESSION_KEY, []);

        return CartRules::normalise(is_array($stored) ? $stored : []);
    }

    public function count(): int
    {
        return count($this->ids());
    }

    public function contains(int $entryId): bool
    {
        return in_array($entryId, $this->ids(), true);
    }

    /**
     * @return 'added'|'present'|'full'|'invalid'|'unavailable'|'mixed'
     */
    public function add(int $entryId): string
    {
        $entry = $this->findLive($entryId);
        if ($entry === null || !Plugin::getInstance()->products->isPurchasable($entry)) {
            return 'unavailable';
        }

        // Sessions and downloads are checked out separately, so one cart holds only one kind.
        $kind = Plugin::getInstance()->products->value($entry)?->kind ?? ProductKind::DOWNLOAD;
        foreach ($this->ids() as $id) {
            $other = $this->findLive($id);
            if ($other !== null && Plugin::getInstance()->products->value($other)?->kind !== $kind) {
                return 'mixed';
            }
        }

        $result = CartRules::add($this->ids(), $entryId);
        if ($result['status'] === 'added') {
            $this->save($result['ids']);
        }

        return $result['status'];
    }

    public function remove(int $entryId): void
    {
        $this->save(CartRules::withoutIds($this->ids(), [$entryId]));
    }

    /**
     * Loads the cart's entries, keeps only those still purchasable and removes the rest from
     * the cart. Call this before showing the cart or starting a checkout.
     *
     * @return array{items: list<Entry>, dropped: int}
     */
    public function sync(): array
    {
        $ids = $this->ids();
        $items = [];
        $purchasable = [];
        foreach ($ids as $id) {
            $entry = $this->findLive($id);
            if ($entry !== null && Plugin::getInstance()->products->isPurchasable($entry)) {
                $items[(int)$id] = $entry;
                $purchasable[] = (int)$id;
            }
        }

        $partition = CartRules::partition($ids, $purchasable);
        if ($partition['dropped'] !== []) {
            $this->save($partition['kept']);
        }

        $ordered = [];
        foreach ($partition['kept'] as $id) {
            $ordered[] = $items[$id];
        }

        return ['items' => $ordered, 'dropped' => count($partition['dropped'])];
    }

    /**
     * Upsells offered for the whole cart: merged across items, de-duplicated, and never an item
     * already in the cart.
     *
     * @param list<Entry> $entries
     * @return list<Entry>
     */
    public function upsellsFor(array $entries): array
    {
        $products = Plugin::getInstance()->products;
        $byId = [];
        $perItem = [];
        foreach ($entries as $entry) {
            $ids = [];
            foreach ($products->validUpsells($entry) as $upsell) {
                $byId[(int)$upsell->id] = $upsell;
                $ids[] = (int)$upsell->id;
            }
            $perItem[] = $ids;
        }

        $cartIds = array_map(static fn(Entry $entry) => (int)$entry->id, $entries);
        $merged = CartRules::mergeUpsells($perItem, $cartIds);

        return array_values(array_map(static fn(int $id) => $byId[$id], $merged));
    }

    /**
     * Only accepts upsells that the cart actually offers. Anything else posted is ignored.
     *
     * @param list<Entry> $entries
     * @param list<int> $selectedIds
     * @return list<Entry>
     */
    public function resolveUpsells(array $entries, array $selectedIds): array
    {
        $allowed = [];
        foreach ($this->upsellsFor($entries) as $upsell) {
            $allowed[(int)$upsell->id] = $upsell;
        }

        $out = [];
        foreach (OfferSelection::accepted(array_keys($allowed), $selectedIds) as $id) {
            $out[] = $allowed[$id];
        }

        return $out;
    }

    /**
     * @param list<Entry> $entries
     * @return array{amount: int, total: string}
     */
    public function basketTotals(array $entries): array
    {
        $amount = 0;
        $currency = null;
        foreach ($entries as $entry) {
            $product = Plugin::getInstance()->products->value($entry);
            $amount += (int)($product?->effectivePrice() ?? 0);
            $currency ??= $product?->currency;
        }
        $currency ??= Plugin::getInstance()->getSettings()->currency;

        return ['amount' => $amount, 'total' => Money::format($amount, (string)$currency)];
    }

    /**
     * Remembers which entries a Checkout Session contains. Called once the session exists.
     *
     * @param list<int> $entryIds
     */
    public function rememberCheckout(string $stripeSessionId, array $entryIds): void
    {
        $session = Craft::$app->getSession();
        $pending = $session->get(self::PENDING_KEY, []);
        $pending = CartRules::rememberCheckout(is_array($pending) ? $pending : [], $stripeSessionId, $entryIds);
        $session->set(self::PENDING_KEY, $pending);
    }

    /**
     * Called on the thanks page. Removes only the entries that the matching checkout bought, so
     * a buy-now purchase never empties a cart that holds other items.
     */
    public function forgetCheckout(string $stripeSessionId): void
    {
        $session = Craft::$app->getSession();
        $pending = $session->get(self::PENDING_KEY, []);
        if (!is_array($pending) || !isset($pending[$stripeSessionId])) {
            return;
        }

        $purchased = array_map('intval', $pending[$stripeSessionId]);
        unset($pending[$stripeSessionId]);
        $session->set(self::PENDING_KEY, $pending);
        $this->save(CartRules::withoutIds($this->ids(), $purchased));
    }

    /**
     * Entry lookup that respects the current site and only returns live entries.
     */
    private function findLive(int $entryId): ?Entry
    {
        if ($entryId < 1) {
            return null;
        }

        return Entry::find()
            ->id($entryId)
            ->siteId(Craft::$app->getSites()->getCurrentSite()->id)
            ->status(Entry::STATUS_LIVE)
            ->drafts(false)
            ->provisionalDrafts(false)
            ->revisions(false)
            ->one();
    }

    /** @param list<int> $ids */
    private function save(array $ids): void
    {
        Craft::$app->getSession()->set(self::SESSION_KEY, CartRules::normalise($ids));
    }
}
