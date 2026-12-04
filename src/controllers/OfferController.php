<?php

declare(strict_types=1);

namespace roogul\handoff\controllers;

use Craft;
use craft\elements\Entry;
use craft\web\Controller;
use roogul\handoff\errors\NotPurchasableException;
use roogul\handoff\domain\RateLimit;
use roogul\handoff\Plugin;
use yii\web\NotFoundHttpException;
use yii\web\Response;

class OfferController extends Controller
{
    protected array|bool|int $allowAnonymous = ['index'];

    public function actionIndex(): Response
    {
        $marketingOptIn = $this->readMarketingOptIn();
        if ($this->request->getQueryParam('cart')) {
            return $this->cartOffer($marketingOptIn);
        }

        $entryId = (int)$this->request->getRequiredQueryParam('entryId');
        $site = Craft::$app->getSites()->getCurrentSite();
        $entry = Entry::find()
            ->id($entryId)
            ->siteId($site->id)
            ->status(Entry::STATUS_LIVE)
            ->drafts(false)
            ->revisions(false)
            ->one();

        if (!$entry || !Plugin::getInstance()->products->isPurchasable($entry)) {
            throw new NotFoundHttpException('Product not found.');
        }

        $settings = Plugin::getInstance()->getSettings();
        $upsells = Plugin::getInstance()->products->validUpsells($entry);
        if ($upsells === []) {
            // Normally unreachable (start only sends buyers here when upsells exist), so a GET
            // that lands here is a race or a direct hit. It still creates a Stripe session, so
            // it shares the checkout throttle.
            if (!RateLimit::allowClient('checkout', 60, 600)) {
                return $this->tooManyAttempts($entry->getUrl() ?: '/');
            }
            try {
                return $this->redirect(
                    Plugin::getInstance()->checkout->createSession((int)$entry->id, [], $marketingOptIn),
                    303,
                );
            } catch (NotPurchasableException $e) {
                Craft::$app->getSession()->setError($e->getMessage());
                return $this->redirect($e->redirectUrl ?: ($entry->getUrl() ?: '/'));
            }
        }

        $basket = Plugin::getInstance()->cart->basketTotals([$entry]);

        return Plugin::getInstance()->renderStorefront('handoff/offer', 'handoff-by-roogul/offer', [
            'entry' => $entry,
            'items' => [$entry],
            'cartMode' => false,
            'basketAmount' => $basket['amount'],
            'basketTotal' => $basket['total'],
            'upsells' => $upsells,
            'products' => Plugin::getInstance()->products,
            'collectMarketingConsent' => (bool)$settings->crmCollectMarketingConsent,
            'marketingConsentLabel' => (string)$settings->crmMarketingConsentLabel,
            'marketingOptIn' => $marketingOptIn,
        ]);
    }

    /**
     * Offer step for cart checkout. Shows upsells from every cart item. Skips straight to Stripe
     * when the admin has switched the cart offer step off or the cart has no upsells.
     */
    private function cartOffer(bool $marketingOptIn): Response
    {
        $cartUrl = Plugin::getInstance()->storefrontUrl('cart');
        $cart = Plugin::getInstance()->cart;
        $sync = $cart->sync();
        $refusal = $cart->checkoutRefusal($sync);
        if ($refusal !== null) {
            Craft::$app->getSession()->setError($refusal);
            return $this->redirect($cartUrl);
        }

        $items = $sync['items'];
        $entryIds = array_map(static fn(Entry $entry) => (int)$entry->id, $items);
        $settings = Plugin::getInstance()->getSettings();
        $upsells = $cart->upsellsFor($items);
        if (!$settings->cartOfferStep || $upsells === []) {
            if (!RateLimit::allowClient('checkout', 60, 600)) {
                return $this->tooManyAttempts($cartUrl);
            }
            try {
                return $this->redirect(
                    Plugin::getInstance()->checkout->createCartSession($entryIds, [], $marketingOptIn),
                    303,
                );
            } catch (NotPurchasableException $e) {
                Craft::$app->getSession()->setError($e->getMessage());
                return $this->redirect($e->redirectUrl ?: $cartUrl);
            }
        }

        $basket = $cart->basketTotals($items);

        return Plugin::getInstance()->renderStorefront('handoff/offer', 'handoff-by-roogul/offer', [
            'entry' => $items[0],
            'items' => $items,
            'cartMode' => true,
            'basketAmount' => $basket['amount'],
            'basketTotal' => $basket['total'],
            'upsells' => $upsells,
            'products' => Plugin::getInstance()->products,
            'collectMarketingConsent' => (bool)$settings->crmCollectMarketingConsent,
            'marketingConsentLabel' => (string)$settings->crmMarketingConsentLabel,
            'marketingOptIn' => $marketingOptIn,
        ]);
    }

    private function tooManyAttempts(string $back): Response
    {
        Craft::$app->getSession()->setError(Craft::t(
            'handoff-by-roogul',
            'Too many checkout attempts. Please wait a bit and try again.',
        ));

        return $this->redirect($back);
    }

    private function readMarketingOptIn(): bool
    {
        $raw = $this->request->getQueryParam('marketingOptIn');

        return $raw === '1' || $raw === 1 || $raw === true || $raw === 'true' || $raw === 'yes';
    }
}
