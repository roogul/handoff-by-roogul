<?php

declare(strict_types=1);

namespace roogul\handoff\variables;

use Craft;
use craft\elements\Entry;
use craft\helpers\Html;
use craft\helpers\UrlHelper;
use DateTimeInterface;
use roogul\handoff\domain\Money;
use roogul\handoff\Plugin;
use Twig\Markup;

class HandoffVariable
{
    /**
     * Renders a buy form. Returns an empty string when the entry is not currently sellable,
     * including when it is disabled, unsynced, or priced at zero.
     * Posts to the offer start action, which skips to Stripe when there are no upsells.
     *
     * The `label` option is HTML (so it can hold an icon). Escape anything built from content.
     *
     * @param array{label?: string, class?: string} $options
     */
    public function buyForm(mixed $entry, array $options = []): Markup
    {
        if (!$entry instanceof Entry || !Plugin::getInstance()->products->isPurchasable($entry)) {
            return new Markup('', Craft::$app->charset);
        }

        $settings = Plugin::getInstance()->getSettings();
        $label = (string)($options['label'] ?? Craft::t('handoff-by-roogul', 'Buy now'));
        $class = trim((string)($options['class'] ?? ''));
        $html = Html::beginForm(UrlHelper::actionUrl('handoff-by-roogul/checkout/start'), 'post', [
            'class' => 'shop-buy-form',
            'accept-charset' => 'UTF-8',
        ]);
        $html .= Html::csrfInput();
        $html .= Html::hiddenInput('entryId', (string)$entry->id);

        if ($settings->crmCollectMarketingConsent) {
            $consentLabel = Html::encode($settings->crmMarketingConsentLabel);
            $html .= '<label class="shop-marketing-opt-in">'
                . Html::checkbox('marketingOptIn', false, ['value' => '1', 'uncheck' => null])
                . ' <span>' . $consentLabel . '</span>'
                . '</label>';
        }

        $html .= Html::submitButton($label, [
            'class' => trim('shop-buy-button ' . $class),
        ]);
        $html .= Html::endForm();

        return new Markup($html, Craft::$app->charset);
    }

    /**
     * Renders an "Add to cart" form. Returns an empty string when the entry is not currently
     * sellable. Buyers check out from the cart page, so this does not go to Stripe directly.
     * The `label` option is HTML, as for buyForm().
     *
     * @param array{label?: string, class?: string} $options
     */
    public function addToCartForm(mixed $entry, array $options = []): Markup
    {
        if (!$entry instanceof Entry || !Plugin::getInstance()->products->isPurchasable($entry)) {
            return new Markup('', Craft::$app->charset);
        }

        $label = (string)($options['label'] ?? Craft::t('handoff-by-roogul', 'Add to cart'));
        $class = trim((string)($options['class'] ?? ''));
        $html = Html::beginForm(UrlHelper::actionUrl('handoff-by-roogul/cart/add'), 'post', [
            'class' => 'shop-cart-form',
            'accept-charset' => 'UTF-8',
        ]);
        $html .= Html::csrfInput();
        $html .= Html::hiddenInput('entryId', (string)$entry->id);
        $html .= Html::submitButton($label, [
            'class' => trim('shop-cart-button ' . $class),
        ]);
        $html .= Html::endForm();

        return new Markup($html, Craft::$app->charset);
    }

    /**
     * Number of items in the current browser's cart. Not checked against availability until the
     * cart page loads.
     */
    public function cartCount(): int
    {
        return Plugin::getInstance()->cart->count();
    }

    public function isInCart(mixed $entry): bool
    {
        if (!$entry instanceof Entry) {
            return false;
        }

        return Plugin::getInstance()->cart->contains((int)$entry->id);
    }

    /**
     * Formatted selling price (sale price when live, otherwise catalogue).
     */
    public function price(mixed $entry): string
    {
        if (!$entry instanceof Entry) {
            return '';
        }
        $product = Plugin::getInstance()->products->value($entry);
        $amount = $product?->effectivePrice();
        if ($product === null || $amount === null) {
            return '';
        }

        return Money::format($amount, $product->currency ?: Plugin::getInstance()->getSettings()->currency);
    }

    /**
     * Catalogue / RRP. Empty when not on sale (use price() alone).
     */
    public function compareAtPrice(mixed $entry): string
    {
        if (!$entry instanceof Entry) {
            return '';
        }
        $product = Plugin::getInstance()->products->value($entry);
        $amount = $product?->compareAtPrice();
        if ($product === null || $amount === null) {
            return '';
        }

        return Money::format($amount, $product->currency ?: Plugin::getInstance()->getSettings()->currency);
    }

    /**
     * Always the catalogue price, even during a sale.
     */
    public function regularPrice(mixed $entry): string
    {
        if (!$entry instanceof Entry) {
            return '';
        }
        $product = Plugin::getInstance()->products->value($entry);
        if ($product === null || $product->price === null) {
            return '';
        }

        return Money::format($product->price, $product->currency ?: Plugin::getInstance()->getSettings()->currency);
    }

    public function isOnSale(mixed $entry): bool
    {
        if (!$entry instanceof Entry) {
            return false;
        }
        $product = Plugin::getInstance()->products->value($entry);

        return $product?->isOnSale() ?? false;
    }

    public function saleEndsAt(mixed $entry): ?DateTimeInterface
    {
        if (!$entry instanceof Entry) {
            return null;
        }

        return Plugin::getInstance()->products->value($entry)?->saleEndDate();
    }

    public function saleStartsAt(mixed $entry): ?DateTimeInterface
    {
        if (!$entry instanceof Entry) {
            return null;
        }

        return Plugin::getInstance()->products->value($entry)?->saleStartDate();
    }

    /**
     * Formatted offer (upsell) price, for example £9.00.
     */
    public function offerPrice(mixed $entry): string
    {
        if (!$entry instanceof Entry) {
            return '';
        }
        $product = Plugin::getInstance()->products->value($entry);
        if ($product === null || $product->offerPrice === null) {
            return '';
        }

        return Money::format($product->offerPrice, $product->currency ?: Plugin::getInstance()->getSettings()->currency);
    }

    /**
     * Storefront page URL under the configured prefix, for example craft.handoff.url('resend').
     *
     * @param array<string, scalar> $query
     */
    public function url(string $path = '', array $query = []): string
    {
        return Plugin::getInstance()->storefrontUrl($path, $query);
    }

    /**
     * Minor-unit amount this entry is offered at as an upsell: the Offer price if set, otherwise the
     * regular or sale price in effect. Null when the entry has no product.
     */
    public function upsellAmount(mixed $entry): ?int
    {
        if (!$entry instanceof Entry) {
            return null;
        }

        return Plugin::getInstance()->products->value($entry)?->upsellAmount();
    }

    /**
     * Formatted upsell price, for example £9.00. Empty when the entry has no product.
     */
    public function upsellPrice(mixed $entry): string
    {
        if (!$entry instanceof Entry) {
            return '';
        }
        $product = Plugin::getInstance()->products->value($entry);
        $amount = $product?->upsellAmount();
        if ($product === null || $amount === null) {
            return '';
        }

        return Money::format($amount, $product->currency ?: Plugin::getInstance()->getSettings()->currency);
    }

    /**
     * @return list<Entry>
     */
    public function upsells(mixed $entry): array
    {
        if (!$entry instanceof Entry) {
            return [];
        }

        return Plugin::getInstance()->products->validUpsells($entry);
    }

    public function isPurchasable(mixed $entry): bool
    {
        return $entry instanceof Entry && Plugin::getInstance()->products->isPurchasable($entry);
    }

    /** `inclusive` or `exclusive` — from Handoff → Settings → Checkout. */
    public function taxBehavior(): string
    {
        return Plugin::getInstance()->getSettings()->taxBehavior;
    }
}
