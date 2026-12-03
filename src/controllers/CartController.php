<?php

declare(strict_types=1);

namespace roogul\handoff\controllers;

use Craft;
use craft\web\Controller;
use roogul\handoff\domain\CartRules;
use roogul\handoff\domain\Money;
use roogul\handoff\domain\RateLimit;
use roogul\handoff\errors\NotPurchasableException;
use roogul\handoff\Plugin;
use yii\web\Response;

class CartController extends Controller
{
    protected array|bool|int $allowAnonymous = ['index', 'add', 'remove', 'checkout', 'create'];

    public function actionIndex(): Response
    {
        $cart = Plugin::getInstance()->cart;
        $sync = $cart->sync();
        $totals = $cart->basketTotals($sync['items']);
        $discountMatch = Plugin::getInstance()->discounts->bestForEntries($sync['items']);
        $settings = Plugin::getInstance()->getSettings();

        $lineDiscounts = [];
        if ($discountMatch !== null) {
            $products = Plugin::getInstance()->products;
            foreach ($sync['items'] as $item) {
                $entryId = (int)$item->id;
                $lineSaving = $discountMatch->lineSavings[$entryId] ?? 0;
                if ($lineSaving <= 0) {
                    continue;
                }
                $product = $products->value($item);
                $originalAmount = $product?->effectivePrice();
                if ($product === null || $originalAmount === null) {
                    continue;
                }
                $lineDiscounts[$entryId] = [
                    'reason' => $discountMatch->name,
                    'original' => Money::format($originalAmount, $product->currency),
                    'discounted' => Money::format(max(0, $originalAmount - $lineSaving), $product->currency),
                ];
            }
        }

        return Plugin::getInstance()->renderStorefront('handoff/cart', 'handoff-by-roogul/cart', [
            'items' => $sync['items'],
            'dropped' => $sync['dropped'],
            'subtotal' => $totals['total'],
            'discount' => $discountMatch ? [
                'name' => $discountMatch->name,
                'saving' => Money::format($discountMatch->saving, $discountMatch->currency),
                'amount' => $discountMatch->saving,
            ] : null,
            'lineDiscounts' => $lineDiscounts,
            'total' => $discountMatch ? Money::format($discountMatch->total, $discountMatch->currency) : $totals['total'],
            'collectMarketingConsent' => (bool)$settings->crmCollectMarketingConsent,
            'marketingConsentLabel' => (string)$settings->crmMarketingConsentLabel,
            'cartUrl' => Plugin::getInstance()->storefrontUrl('cart'),
            'maxItems' => CartRules::MAX_ITEMS,
            'siteName' => Craft::$app->getSites()->getCurrentSite()->name,
        ]);
    }

    public function actionAdd(): Response
    {
        $this->requirePostRequest();
        $entryId = (int)$this->request->getRequiredBodyParam('entryId');
        $session = Craft::$app->getSession();

        switch (Plugin::getInstance()->cart->add($entryId)) {
            case 'added':
                $session->setNotice(Craft::t('handoff-by-roogul', 'Added to your cart.'));
                break;
            case 'present':
                $session->setNotice(Craft::t('handoff-by-roogul', 'That’s already in your cart.'));
                break;
            case 'full':
                $session->setError(Craft::t('handoff-by-roogul', 'Your cart is full. Check out, or remove an item, to add more.'));
                break;
            default:
                $session->setError(Craft::t('handoff-by-roogul', 'This product isn’t available.'));
        }

        return $this->redirect($this->request->getReferrer() ?: Plugin::getInstance()->storefrontUrl('cart'), 303);
    }

    public function actionRemove(): Response
    {
        $this->requirePostRequest();
        $entryId = (int)$this->request->getRequiredBodyParam('entryId');
        Plugin::getInstance()->cart->remove($entryId);

        return $this->redirect(Plugin::getInstance()->storefrontUrl('cart'), 303);
    }

    /**
     * Starts checkout for the whole cart, through the cart offer step when it is switched on.
     */
    public function actionCheckout(): Response
    {
        $this->requirePostRequest();
        $cartUrl = Plugin::getInstance()->storefrontUrl('cart');
        if (!RateLimit::allowClient('checkout', 20, 3600)) {
            Craft::$app->getSession()->setError(Craft::t(
                'handoff-by-roogul',
                'Too many checkout attempts. Please wait a bit and try again.',
            ));
            return $this->redirect($cartUrl, 303);
        }

        $cart = Plugin::getInstance()->cart;
        $sync = $cart->sync();
        if ($sync['items'] === []) {
            Craft::$app->getSession()->setError(Craft::t('handoff-by-roogul', 'Your cart is empty.'));
            return $this->redirect($cartUrl, 303);
        }
        if ($sync['dropped'] > 0) {
            Craft::$app->getSession()->setError(Craft::t(
                'handoff-by-roogul',
                'Some items are no longer available and have been removed from your cart. Check your cart and try again.',
            ));
            return $this->redirect($cartUrl, 303);
        }

        try {
            $result = Plugin::getInstance()->checkout->startCart(
                array_map(static fn($entry) => (int)$entry->id, $sync['items']),
                $this->readMarketingOptIn(),
            );
        } catch (NotPurchasableException $e) {
            Craft::$app->getSession()->setError($e->getMessage());
            return $this->redirect($cartUrl, 303);
        }

        return $this->redirect($result['url'], 303);
    }

    /**
     * Posted from the cart offer step. Accepts only upsells the cart offers.
     */
    public function actionCreate(): Response
    {
        $this->requirePostRequest();
        $cartUrl = Plugin::getInstance()->storefrontUrl('cart');
        if (!RateLimit::allowClient('checkout', 20, 3600)) {
            Craft::$app->getSession()->setError(Craft::t(
                'handoff-by-roogul',
                'Too many checkout attempts. Please wait a bit and try again.',
            ));
            return $this->redirect($cartUrl, 303);
        }

        $cart = Plugin::getInstance()->cart;
        $sync = $cart->sync();
        if ($sync['items'] === []) {
            Craft::$app->getSession()->setError(Craft::t('handoff-by-roogul', 'Your cart is empty.'));
            return $this->redirect($cartUrl, 303);
        }
        if ($sync['dropped'] > 0) {
            Craft::$app->getSession()->setError(Craft::t(
                'handoff-by-roogul',
                'Some items are no longer available and have been removed from your cart. Check your cart and try again.',
            ));
            return $this->redirect($cartUrl, 303);
        }

        $upsells = $this->request->getBodyParam('upsellEntryIds', []);
        if (!is_array($upsells)) {
            $upsells = [];
        }
        $upsellIds = array_values(array_filter(array_map('intval', $upsells)));

        try {
            $url = Plugin::getInstance()->checkout->createCartSession(
                array_map(static fn($entry) => (int)$entry->id, $sync['items']),
                $upsellIds,
                $this->readMarketingOptIn(),
            );
        } catch (NotPurchasableException $e) {
            Craft::$app->getSession()->setError($e->getMessage());
            return $this->redirect($e->redirectUrl ?: $cartUrl, 303);
        }

        return $this->redirect($url, 303);
    }

    private function readMarketingOptIn(): bool
    {
        $raw = $this->request->getBodyParam('marketingOptIn', $this->request->getQueryParam('marketingOptIn'));

        return $raw === '1' || $raw === 1 || $raw === true || $raw === 'true' || $raw === 'on' || $raw === 'yes';
    }
}
