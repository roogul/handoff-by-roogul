<?php

declare(strict_types=1);

namespace roogul\handoff\controllers;

use Craft;
use craft\web\Controller;
use roogul\handoff\domain\RateLimit;
use roogul\handoff\errors\NotPurchasableException;
use roogul\handoff\Plugin;
use yii\web\Response;

class CheckoutController extends Controller
{
    protected array|bool|int $allowAnonymous = ['create', 'start'];

    public function actionStart(): Response
    {
        $this->requirePostRequest();
        if (!RateLimit::allowClient('checkout', 20, 3600)) {
            Craft::$app->getSession()->setError(Craft::t(
                'handoff-by-roogul',
                'Too many checkout attempts. Please wait a bit and try again.',
            ));
            return $this->redirect($this->request->getReferrer() ?: '/');
        }
        $entryId = (int)$this->request->getRequiredBodyParam('entryId');
        $marketingOptIn = $this->readMarketingOptIn();
        try {
            $result = Plugin::getInstance()->checkout->start($entryId, $marketingOptIn);
        } catch (NotPurchasableException $e) {
            Craft::$app->getSession()->setError($e->getMessage());
            return $this->redirect($e->redirectUrl ?: ($this->request->getReferrer() ?: '/'));
        }

        return $this->redirect($result['url'], 303);
    }

    public function actionCreate(): Response
    {
        $this->requirePostRequest();
        if (!RateLimit::allowClient('checkout', 20, 3600)) {
            Craft::$app->getSession()->setError(Craft::t(
                'handoff-by-roogul',
                'Too many checkout attempts. Please wait a bit and try again.',
            ));
            return $this->redirect($this->request->getReferrer() ?: '/');
        }
        $entryId = (int)$this->request->getRequiredBodyParam('entryId');
        $upsells = $this->request->getBodyParam('upsellEntryIds', []);
        if (!is_array($upsells)) {
            $upsells = [];
        }
        $upsellIds = array_values(array_filter(array_map('intval', $upsells)));
        $marketingOptIn = $this->readMarketingOptIn();

        try {
            $url = Plugin::getInstance()->checkout->createSession($entryId, $upsellIds, $marketingOptIn);
        } catch (NotPurchasableException $e) {
            Craft::$app->getSession()->setError($e->getMessage());
            return $this->redirect($e->redirectUrl ?: ($this->request->getReferrer() ?: '/'));
        }

        return $this->redirect($url, 303);
    }

    private function readMarketingOptIn(): bool
    {
        $raw = $this->request->getBodyParam('marketingOptIn', $this->request->getQueryParam('marketingOptIn'));

        return $raw === '1' || $raw === 1 || $raw === true || $raw === 'true' || $raw === 'on' || $raw === 'yes';
    }
}
