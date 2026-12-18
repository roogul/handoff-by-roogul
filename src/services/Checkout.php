<?php

declare(strict_types=1);

namespace roogul\handoff\services;

use Craft;
use craft\base\Component;
use craft\elements\Entry;
use roogul\handoff\domain\CheckoutEmail;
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
                'url' => Plugin::getInstance()->storefrontUrl('offer', $params),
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
    public function startCart(array $entryIds, bool $marketingOptIn = false, ?string $customerEmail = null): array
    {
        $settings = Plugin::getInstance()->getSettings();
        $email = $this->resolveCartEmail($customerEmail);
        $entries = $this->requireCartEntries($entryIds);
        if ($settings->cartOfferStep && Plugin::getInstance()->cart->upsellsFor($entries) !== []) {
            $params = ['cart' => '1'];
            if ($marketingOptIn) {
                $params['marketingOptIn'] = '1';
            }

            return [
                'type' => 'offer',
                'url' => Plugin::getInstance()->storefrontUrl('offer', $params),
            ];
        }

        return [
            'type' => 'checkout',
            'url' => $this->createCartSession($entryIds, [], $marketingOptIn, $email),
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
            null,
        );
    }

    /**
     * Cart checkout. Every cart item goes into one Checkout Session. Upsells are checked against
     * the cart as a whole.
     *
     * @param list<int> $entryIds
     * @param list<int> $selectedUpsellIds
     */
    public function createCartSession(
        array $entryIds,
        array $selectedUpsellIds = [],
        bool $marketingOptIn = false,
        ?string $customerEmail = null,
    ): string {
        $entries = $this->requireCartEntries($entryIds);
        $upsells = Plugin::getInstance()->cart->resolveUpsells($entries, $selectedUpsellIds);
        $email = $this->resolveCartEmail($customerEmail);

        return $this->checkoutFor(
            $entries,
            $upsells,
            $marketingOptIn,
            Plugin::getInstance()->storefrontUrl('cart'),
            $email,
        );
    }

    /**
     * Builds one Checkout Session from the primary entries and the accepted upsells, then records
     * which entries it contains so the cart can be cleared on the thanks page.
     *
     * @param non-empty-list<Entry> $entries
     * @param list<Entry> $upsells
     */
    private function checkoutFor(
        array $entries,
        array $upsells,
        bool $marketingOptIn,
        string $cancelUrl,
        ?string $customerEmail,
    ): string {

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
            $upsellPriceId = $upsellProduct?->upsellStripePriceId();
            if ($upsellPriceId === null || $upsellPriceId === '') {
                // Never drop an extra silently: the buyer chose it, so they must not be charged without it.
                throw new NotPurchasableException(
                    Craft::t('handoff-by-roogul', 'One of your extras isn’t available right now. Please try again.'),
                    $backUrl,
                );
            }
            $lines[] = new CheckoutLine($upsellPriceId, (int)$upsell->id);
        }

        $kinds = [];
        foreach (array_merge($entries, $upsells) as $item) {
            $kinds[] = Plugin::getInstance()->products->value($item)?->kind ?? ProductKind::DOWNLOAD;
        }

        $hasSession = in_array(ProductKind::SESSION, $kinds, true);
        $hasDownload = in_array(ProductKind::DOWNLOAD, $kinds, true);

        if ($hasSession && $hasDownload) {
            $version = ConsentVersionRecord::find()->orderBy(['version' => SORT_DESC])->one();
            $downloadText = $version ? (string)$version->text : $settings->consentText;
            $consentVersion = ConsentCopy::MIXED_VERSION;
            $consentText = ConsentCopy::combine($downloadText, $settings->sessionConsentText);
        } elseif ($hasSession) {
            // Session terms are plain acceptance text, not the download waiver. They are not numbered yet.
            $consentVersion = ConsentCopy::SESSION_VERSION;
            $consentText = $settings->sessionConsentText;
        } else {
            $version = ConsentVersionRecord::find()->orderBy(['version' => SORT_DESC])->one();
            $consentVersion = $version ? (string)$version->version : (string)$settings->consentTextVersion;
            $consentText = $version ? (string)$version->text : $settings->consentText;
        }

        $success = Plugin::getInstance()->storefrontUrl('thanks');
        $success .= (str_contains($success, '?') ? '&' : '?') . 'session_id={CHECKOUT_SESSION_ID}';

        // Only honour opt-in when the client chose to collect it (unticked = false).
        $optIn = $settings->crmCollectMarketingConsent && $marketingOptIn;

        // Ad conversions need the buyer's marketing consent. Read it now, while the browser is here.
        $adContext = Plugin::getInstance()->ads->contextForCheckout();

        $discount = Plugin::getInstance()->discounts->bestForEntries($entries, $upsells);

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
            adConsent: $adContext->consent,
            adConsentAt: $adContext->consentAt,
            stripeCouponId: $discount?->stripeCouponId,
            customerEmail: $customerEmail,
            expiresAt: $settings->checkoutSessionExpiresAt(),
        );

        $params = (new CheckoutSessionBuilder())->params($request);
        try {
            $session = (new StripeClientFactory())->make($secret)->checkout->sessions->create($params, StripeClientFactory::idempotent());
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

        $cart = Plugin::getInstance()->cart;
        $cart->rememberCheckout(
            (string)$session->id,
            array_map(static fn($line) => $line->entryId, $lines),
        );
        // Email has been handed to Stripe; don't keep it in the browser session.
        $cart->rememberCheckoutEmail(null);
        Plugin::getInstance()->ads->rememberContext((string)$session->id, $adContext);

        return $session->url;
    }

    /**
     * Remembers a valid cart email and enforces it when abandoned checkout recovery is on.
     */
    private function resolveCartEmail(?string $customerEmail): ?string
    {
        $cart = Plugin::getInstance()->cart;
        $email = CheckoutEmail::normalise($customerEmail) ?? $cart->checkoutEmail();
        $settings = Plugin::getInstance()->getSettings();

        if ($email !== null && !CheckoutEmail::isValid($email)) {
            throw new NotPurchasableException(
                Craft::t('handoff-by-roogul', 'Enter a valid email address.'),
                Plugin::getInstance()->storefrontUrl('cart'),
            );
        }

        if ($settings->abandonedCheckoutEnabled && ($email === null || !CheckoutEmail::isValid($email))) {
            throw new NotPurchasableException(
                Craft::t('handoff-by-roogul', 'Enter your email address to continue to checkout.'),
                Plugin::getInstance()->storefrontUrl('cart'),
            );
        }

        if ($email !== null) {
            $cart->rememberCheckoutEmail($email);
        }

        return $email;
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
                Plugin::getInstance()->storefrontUrl('cart'),
            );
        }

        $entries = [];
        foreach ($entryIds as $id) {
            $entries[] = $this->requirePurchasableEntry((int)$id, Plugin::getInstance()->storefrontUrl('cart'));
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
