<?php

declare(strict_types=1);

namespace roogul\handoff\services;

use Craft;
use craft\base\Component;
use craft\elements\Entry;
use roogul\handoff\domain\CartRules;
use roogul\handoff\domain\CheckoutEmail;
use roogul\handoff\domain\Money;
use roogul\handoff\domain\OfferSelection;
use roogul\handoff\domain\ProductKind;
use roogul\handoff\domain\ThanksAccess;
use roogul\handoff\Plugin;
use yii\web\Cookie;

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
    /** Email collected on the cart, kept through the offer step into Stripe Checkout. */
    private const EMAIL_KEY = 'handoff-by-roogul:checkout-email';
    /** Signed (Craft cookie validation), HttpOnly, one day. Holds session ID => claim time. */
    private const THANKS_COOKIE = 'handoff_thanks';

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
     * @return 'added'|'present'|'full'|'invalid'|'unavailable'
     */
    public function add(int $entryId): string
    {
        $entry = $this->findLive($entryId);
        if ($entry === null || !Plugin::getInstance()->products->isPurchasable($entry)) {
            return 'unavailable';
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
     * Items whose Stripe Prices are still catching up with a price edit stay in the cart, but
     * are returned in `pendingItems` rather than `items` and counted in `pending`. Show them so
     * the buyer can remove them, and don't start a checkout while `pending` is above zero.
     * A product stays pending for at most Products::PRICE_SYNC_GRACE_SECONDS after its last
     * save; after that it counts as unavailable and is dropped.
     *
     * @return array{items: list<Entry>, pendingItems: list<Entry>, dropped: int, pending: int}
     */
    public function sync(): array
    {
        $ids = $this->ids();
        $products = Plugin::getInstance()->products;
        $items = [];
        $pendingItems = [];
        $keep = [];
        foreach ($ids as $id) {
            $entry = $this->findLive($id);
            $state = $entry !== null ? $products->purchasability($entry) : Products::UNAVAILABLE;
            if ($state === Products::PURCHASABLE) {
                $items[(int)$id] = $entry;
                $keep[] = (int)$id;
            } elseif ($state === Products::PRICE_SYNC_PENDING) {
                $pendingItems[(int)$id] = $entry;
                $keep[] = (int)$id;
            }
        }

        $partition = CartRules::partition($ids, $keep);
        if ($partition['dropped'] !== []) {
            $this->save($partition['kept']);
        }

        $ordered = [];
        $orderedPending = [];
        foreach ($partition['kept'] as $id) {
            if (isset($items[$id])) {
                $ordered[] = $items[$id];
            } elseif (isset($pendingItems[$id])) {
                $orderedPending[] = $pendingItems[$id];
            }
        }

        return [
            'items' => $ordered,
            'pendingItems' => $orderedPending,
            'dropped' => count($partition['dropped']),
            'pending' => count($orderedPending),
        ];
    }

    /**
     * Why a checkout can't start with this cart, or null when it can.
     *
     * Dropped items are reported first: sync() has already removed them from the cart, so the
     * next page won't mention them. Pending items stay in the cart, so the cart page shows them
     * again; the message names them for templates that don't list `pendingItems`.
     *
     * @param array{items: list<Entry>, pendingItems: list<Entry>, dropped: int, pending: int} $sync
     */
    public function checkoutRefusal(array $sync): ?string
    {
        if ($sync['dropped'] > 0) {
            return Craft::t(
                'handoff-by-roogul',
                'Some items are no longer available and have been removed from your cart. Check your cart and try again.',
            );
        }
        if ($sync['pending'] > 0) {
            $titles = array_map(static fn(Entry $entry) => '“' . $entry->title . '”', array_slice($sync['pendingItems'], 0, 3));
            $more = $sync['pending'] - count($titles);

            // Removing them only helps when something else in the cart can be bought.
            $message = $sync['items'] === []
                ? 'Prices for {items} are being updated. Try again in a moment.'
                : 'Prices for {items} are being updated. Try again in a moment, or remove {count, plural, =1{it} other{them}} from your cart to check out now.';

            return Craft::t(
                'handoff-by-roogul',
                $message,
                [
                    'items' => implode(', ', $titles) . ($more > 0 ? ' ' . Craft::t('handoff-by-roogul', 'and {count} more', ['count' => $more]) : ''),
                    'count' => $sync['pending'],
                ],
            );
        }
        if ($sync['items'] === []) {
            return Craft::t('handoff-by-roogul', 'Your cart is empty.');
        }

        return null;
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
     * Stores the cart checkout email for the offer step and Stripe customer_email.
     * Pass null to clear.
     */
    public function rememberCheckoutEmail(?string $email): void
    {
        $session = Craft::$app->getSession();
        $normalised = CheckoutEmail::normalise($email);
        if ($normalised === null) {
            $session->remove(self::EMAIL_KEY);
            return;
        }
        $session->set(self::EMAIL_KEY, $normalised);
    }

    public function checkoutEmail(): ?string
    {
        return CheckoutEmail::normalise(Craft::$app->getSession()->get(self::EMAIL_KEY));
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
     * Returns when this browser proved it started the given Checkout Session, or null.
     *
     * Must run before forgetCheckout(): the first thanks visit turns the pending-checkout entry
     * into a time-limited claim, so later reloads of the same thanks page keep working.
     */
    public function claimThanks(string $stripeSessionId): ?int
    {
        $now = time();
        $claims = $this->thanksClaims($now);
        $pending = Craft::$app->getSession()->get(self::PENDING_KEY, []);
        if (is_array($pending) && isset($pending[$stripeSessionId]) && !isset($claims[$stripeSessionId])) {
            $claims = ThanksAccess::remember($claims, $stripeSessionId, $now);
            Craft::$app->getResponse()->getCookies()->add(new Cookie(Craft::cookieConfig([
                'name' => self::THANKS_COOKIE,
                'value' => $claims,
                'expire' => $now + ThanksAccess::BROWSER_SECONDS,
            ])));
        }

        return $claims[$stripeSessionId] ?? null;
    }

    /**
     * When this browser claimed the given Checkout Session, without recording anything.
     * Reads only the claim cookie, so it doesn't start a PHP session.
     */
    public function thanksClaimedAt(string $stripeSessionId): ?int
    {
        return $this->thanksClaims(time())[$stripeSessionId] ?? null;
    }

    /** @return array<string, int> */
    private function thanksClaims(int $now): array
    {
        return ThanksAccess::claims(Craft::$app->getRequest()->getCookies()->getValue(self::THANKS_COOKIE), $now);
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
