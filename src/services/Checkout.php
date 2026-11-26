<?php

declare(strict_types=1);

namespace roogul\handoff\services;

use Craft;
use craft\base\Component;
use craft\elements\Entry;
use craft\helpers\UrlHelper;
use roogul\handoff\domain\ConsentCopy;
use roogul\handoff\domain\ProductKind;
use roogul\handoff\errors\NotPurchasableException;
use roogul\handoff\Plugin;
use roogul\handoff\records\ConsentVersionRecord;
use roogul\handoff\stripe\CheckoutLine;
use roogul\handoff\stripe\CheckoutRequest;
use roogul\handoff\stripe\CheckoutSessionBuilder;
use roogul\handoff\stripe\StripeClientFactory;
use Stripe\Exception\ApiErrorException;

class Checkout extends Component
{
    /**
     * Buy now: starts the offer step when the primary has valid upsells; otherwise creates Checkout immediately.
     *
     * @return array{type: 'offer'|'checkout', url: string}
     */
    public function start(int $entryId, bool $marketingOptIn = false): array
    {
        $entry = $this->requirePurchasableEntry($entryId);
        if (Plugin::getInstance()->products->hasValidUpsells($entry)) {
            $params = ['entryId' => $entry->id];
            if ($marketingOptIn) {
                $params['marketingOptIn'] = '1';
            }

            return [
                'type' => 'offer',
                'url' => UrlHelper::siteUrl('handoff/offer', $params),
            ];
        }

        return [
            'type' => 'checkout',
            'url' => $this->createSession((int)$entry->id, [], $marketingOptIn),
        ];
    }

    /**
     * Cart checkout: starts the cart offer step when the admin has it switched on and the cart
     * has upsells; otherwise creates Checkout for the whole cart.
     *
     * @param list<int> $entryIds
     * @return array{type: 'offer'|'checkout', url: string}
     */
    public function startCart(array $entryIds, bool $marketingOptIn = false): array
    {
        $settings = Plugin::getInstance()->getSettings();
        $entries = $this->requireCartEntries($entryIds);
        if ($settings->cartOfferStep && Plugin::getInstance()->cart->upsellsFor($entries) !== []) {
            $params = ['cart' => '1'];
            if ($marketingOptIn) {
                $params['marketingOptIn'] = '1';
            }

            return [
                'type' => 'offer',
                'url' => UrlHelper::siteUrl('handoff/offer', $params),
            ];
        }

        return [
            'type' => 'checkout',
            'url' => $this->createCartSession($entryIds, [], $marketingOptIn),
        ];
    }

    /**
     * Single-product checkout (buy now). Upsells are checked against this product's own list.
     *
     * @param list<int> $upsellEntryIds
     */
    public function createSession(int $entryId, array $upsellEntryIds = [], bool $marketingOptIn = false): string
    {
        $entry = $this->requirePurchasableEntry($entryId);
        $upsells = Plugin::getInstance()->products->resolveSelectedUpsells($entry, $upsellEntryIds);

        return $this->checkoutFor(
            [$entry],
            $upsells,
            $marketingOptIn,
            $entry->getUrl() ?: Craft::$app->getSites()->getCurrentSite()->getBaseUrl(),
        );
    }

    /**
     * Cart checkout. Every cart item goes into one Checkout Session. Upsells are checked against
     * the cart as a whole.
     *
     * @param list<int> $entryIds
     * @param list<int> $selectedUpsellIds
     */
    public function createCartSession(array $entryIds, array $selectedUpsellIds = [], bool $marketingOptIn = false): string
    {
        $entries = $this->requireCartEntries($entryIds);
        $upsells = Plugin::getInstance()->cart->resolveUpsells($entries, $selectedUpsellIds);

        return $this->checkoutFor(
            $entries,
            $upsells,
            $marketingOptIn,
            UrlHelper::siteUrl('handoff/cart'),
        );
    }

    /**
     * Builds one Checkout Session from the primary entries and the accepted upsells, then records
     * which entries it contains so the cart can be cleared on the thanks page.
     *
     * @param non-empty-list<Entry> $entries
     * @param list<Entry> $upsells
     */
    private function checkoutFor(array $entries, array $upsells, bool $marketingOptIn, string $cancelUrl): string
    {
        $primary = $entries[0];
        $backUrl = $primary->getUrl() ?: Craft::$app->getSites()->getCurrentSite()->getBaseUrl();
        $settings = Plugin::getInstance()->getSettings();
        $secret = $settings->parsedSecretKey();
        if ($secret === null) {
            throw new NotPurchasableException(
                Craft::t('handoff-by-roogul', 'This product isn’t ready for sale yet.'),
                $backUrl,
            );
        }

        $lines = [];
        foreach ($entries as $entry) {
            $product = Plugin::getInstance()->products->value($entry);
            $priceId = $product?->effectiveStripePriceId();
            if ($product === null || !$product->stripePriceId || $priceId === null || $priceId === '') {
                throw new NotPurchasableException(
                    Craft::t('handoff-by-roogul', 'This product isn’t ready for sale yet.'),
                    $backUrl,
                );
            }
            $lines[] = new CheckoutLine($priceId, (int)$entry->id);
        }
        foreach ($upsells as $upsell) {
            $upsellProduct = Plugin::getInstance()->products->value($upsell);
            if ($upsellProduct === null || !$upsellProduct->stripeOfferPriceId) {
                continue;
            }
            $lines[] = new CheckoutLine($upsellProduct->stripeOfferPriceId, (int)$upsell->id);
        }

        $kinds = [];
        foreach (array_merge($entries, $upsells) as $item) {
            $kinds[] = Plugin::getInstance()->products->value($item)?->kind ?? ProductKind::DOWNLOAD;
        }
        if (!ProductKind::singleKind($kinds)) {
            throw new NotPurchasableException(
                Craft::t('handoff-by-roogul', 'Sessions and downloads are bought separately. Check out each one on its own.'),
                $backUrl,
            );
        }

        if (in_array(ProductKind::SESSION, $kinds, true)) {
            // Session terms are plain acceptance text, not the download waiver. They are not numbered yet.
            $consentVersion = ConsentCopy::SESSION_VERSION;
            $consentText = $settings->sessionConsentText;
        } else {
            $version = ConsentVersionRecord::find()->orderBy(['version' => SORT_DESC])->one();
            $consentVersion = $version ? (string)$version->version : (string)$settings->consentTextVersion;
            $consentText = $version ? (string)$version->text : $settings->consentText;
        }

        $success = UrlHelper::siteUrl('handoff/thanks');
        $success .= (str_contains($success, '?') ? '&' : '?') . 'session_id={CHECKOUT_SESSION_ID}';

        // Only honour opt-in when the client chose to collect it (unticked = false).
        $optIn = $settings->crmCollectMarketingConsent && $marketingOptIn;

        $request = new CheckoutRequest(
            lines: $lines,
            entryId: (int)$primary->id,
            siteId: (int)$primary->siteId,
            consentMessage: $consentText,
            consentTextVersion: $consentVersion,
            successUrl: $success,
            cancelUrl: $cancelUrl,
            allowPromotionCodes: (bool)$settings->allowPromotionCodes,
            marketingOptIn: $optIn,
        );

        $params = (new CheckoutSessionBuilder())->params($request);
        try {
            $session = (new StripeClientFactory())->make($secret)->checkout->sessions->create($params);
        } catch (ApiErrorException $e) {
            Craft::error($e->getMessage(), __METHOD__);
            throw new NotPurchasableException(
                Craft::t('handoff-by-roogul', 'Checkout could not be started. Please try again.'),
                $backUrl,
            );
        }
        if (!isset($session->url) || !is_string($session->url) || $session->url === '') {
            throw new NotPurchasableException(
                Craft::t('handoff-by-roogul', 'Checkout could not be started. Please try again.'),
                $backUrl,
            );
        }

        Plugin::getInstance()->cart->rememberCheckout(
            (string)$session->id,
            array_map(static fn($line) => $line->entryId, $lines),
        );

        return $session->url;
    }

    /**
     * @param list<int> $entryIds
     * @return non-empty-list<Entry>
     */
    private function requireCartEntries(array $entryIds): array
    {
        if ($entryIds === []) {
            throw new NotPurchasableException(
                Craft::t('handoff-by-roogul', 'Your cart is empty.'),
                UrlHelper::siteUrl('handoff/cart'),
            );
        }

        $entries = [];
        foreach ($entryIds as $id) {
            $entries[] = $this->requirePurchasableEntry((int)$id, UrlHelper::siteUrl('handoff/cart'));
        }

        return $entries;
    }

    private function requirePurchasableEntry(int $entryId, ?string $backOverride = null): Entry
    {
        $site = Craft::$app->getSites()->getCurrentSite();
        $entry = Entry::find()
            ->id($entryId)
            ->siteId($site->id)
            ->status(Entry::STATUS_LIVE)
            ->drafts(false)
            ->provisionalDrafts(false)
            ->revisions(false)
            ->one();

        $back = $backOverride ?? ($entry?->getUrl() ?: $site->getBaseUrl());
        if (!$entry) {
            throw new NotPurchasableException(
                Craft::t('handoff-by-roogul', 'This product isn’t available.'),
                $back,
            );
        }
        if (!Plugin::getInstance()->products->isPurchasable($entry)) {
            throw new NotPurchasableException(
                Craft::t('handoff-by-roogul', 'This product isn’t available.'),
                $backOverride ?? ($entry->getUrl() ?: $back),
            );
        }

        return $entry;
    }
}
