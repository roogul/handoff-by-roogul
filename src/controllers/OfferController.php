<?php

declare(strict_types=1);

namespace roogul\handoff\controllers;

use Craft;
use craft\elements\Entry;
use craft\web\Controller;
use roogul\handoff\errors\NotPurchasableException;
use roogul\handoff\Plugin;
use yii\web\NotFoundHttpException;
use yii\web\Response;

class OfferController extends Controller
{
    protected array|bool|int $allowAnonymous = ['index'];

    public function actionIndex(): Response
    {
        $entryId = (int)$this->request->getRequiredQueryParam('entryId');
        $marketingOptIn = $this->readMarketingOptIn();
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

        return Plugin::getInstance()->renderStorefront('handoff/offer', 'handoff-by-roogul/offer', [
            'entry' => $entry,
            'upsells' => $upsells,
            'products' => Plugin::getInstance()->products,
            'collectMarketingConsent' => (bool)$settings->crmCollectMarketingConsent,
            'marketingConsentLabel' => (string)$settings->crmMarketingConsentLabel,
            'marketingOptIn' => $marketingOptIn,
        ]);
    }

    private function readMarketingOptIn(): bool
    {
        $raw = $this->request->getQueryParam('marketingOptIn');

        return $raw === '1' || $raw === 1 || $raw === true || $raw === 'true' || $raw === 'yes';
    }
}
