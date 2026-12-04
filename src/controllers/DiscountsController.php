<?php

declare(strict_types=1);

namespace roogul\handoff\controllers;

use Craft;
use craft\elements\Entry;
use craft\helpers\UrlHelper;
use craft\web\Controller;
use roogul\handoff\domain\DiscountRules;
use roogul\handoff\domain\Money;
use roogul\handoff\models\Discount;
use roogul\handoff\Plugin;
use yii\web\NotFoundHttpException;
use yii\web\Response;

class DiscountsController extends Controller
{
    public function beforeAction($action): bool
    {
        if (!parent::beforeAction($action)) {
            return false;
        }
        $this->requireCpRequest();
        $this->requirePermission('handoff-by-roogul:manageSettings');

        return true;
    }

    public function actionIndex(): Response
    {
        $discounts = Plugin::getInstance()->discounts->all();

        return $this->renderTemplate('handoff-by-roogul/discounts/index', [
            'title' => Craft::t('handoff-by-roogul', 'Discounts'),
            'selectedSubnavItem' => 'discounts',
            'discounts' => $discounts,
        ]);
    }

    public function actionEdit(?int $discountId = null, ?Discount $discount = null): Response
    {
        if ($discount === null) {
            if ($discountId !== null) {
                $discount = Plugin::getInstance()->discounts->findById($discountId);
                if ($discount === null) {
                    throw new NotFoundHttpException(Craft::t('handoff-by-roogul', 'Discount not found.'));
                }
            } else {
                $discount = new Discount();
                $discount->currency = strtolower(Plugin::getInstance()->getSettings()->currency);
            }
        }

        $eligibleElements = $discount->eligibleEntryIds !== []
            ? Entry::find()->id($discount->eligibleEntryIds)->status(null)->all()
            : [];

        return $this->renderTemplate('handoff-by-roogul/discounts/edit', [
            'title' => $discount->id
                ? $discount->name
                : Craft::t('handoff-by-roogul', 'New discount'),
            'selectedSubnavItem' => 'discounts',
            'discount' => $discount,
            'eligibleElements' => $eligibleElements,
            'currency' => strtoupper($discount->currency),
        ]);
    }

    public function actionSave(): ?Response
    {
        $this->requirePostRequest();

        $id = $this->request->getBodyParam('discountId');
        $discount = ($id !== null && $id !== '')
            ? Plugin::getInstance()->discounts->findById((int)$id)
            : new Discount();

        if ($discount === null) {
            throw new NotFoundHttpException(Craft::t('handoff-by-roogul', 'Discount not found.'));
        }

        $currency = strtolower((string)$this->request->getBodyParam(
            'currency',
            Plugin::getInstance()->getSettings()->currency,
        ));

        $discount->name = trim((string)$this->request->getBodyParam('name', ''));
        $discount->enabled = (bool)$this->request->getBodyParam('enabled', false);
        $discount->requiredQuantity = (int)$this->request->getBodyParam('requiredQuantity', 2);
        $discount->discountType = (string)$this->request->getBodyParam('discountType', DiscountRules::TYPE_PERCENT);
        $discount->currency = $currency;
        $discount->appliesToAll = (bool)$this->request->getBodyParam('appliesToAll', false);

        $rawPercent = trim((string)$this->request->getBodyParam('percentOff', ''));
        $discount->percentOff = $rawPercent !== '' && is_numeric($rawPercent) ? (float)$rawPercent : null;

        $rawAmount = trim((string)$this->request->getBodyParam('amountOff', ''));
        $discount->amountOff = null;
        if ($rawAmount !== '') {
            try {
                $discount->amountOff = Money::toMinor($rawAmount, $currency);
            } catch (\InvalidArgumentException) {
                // Left null; the model's validation asks for a valid amount.
            }
        }

        $rawEligible = $this->request->getBodyParam('eligibleEntryIds', []);
        $discount->eligibleEntryIds = is_array($rawEligible)
            ? array_values(array_unique(array_filter(array_map('intval', $rawEligible))))
            : [];

        if (!Plugin::getInstance()->discounts->save($discount)) {
            Craft::$app->getSession()->setError(Craft::t('handoff-by-roogul', 'Could not save discount.'));
            Craft::$app->getUrlManager()->setRouteParams([
                'discount' => $discount,
            ]);
            return null;
        }

        if ($discount->lastSyncError !== null) {
            Craft::$app->getSession()->setError(Craft::t('handoff-by-roogul', 'Discount saved, but Stripe sync failed: {error}', [
                'error' => $discount->lastSyncError,
            ]));
            return $this->redirect(UrlHelper::cpUrl('handoff-by-roogul/discounts/' . $discount->id));
        }

        Craft::$app->getSession()->setNotice(Craft::t('handoff-by-roogul', 'Discount saved and synced to Stripe.'));

        return $this->redirect(UrlHelper::cpUrl('handoff-by-roogul/discounts'));
    }

    public function actionDelete(): Response
    {
        $this->requirePostRequest();
        $id = (int)$this->request->getRequiredBodyParam('id');
        Plugin::getInstance()->discounts->delete($id);

        if ($this->request->getAcceptsJson()) {
            return $this->asJson(['success' => true]);
        }

        Craft::$app->getSession()->setNotice(Craft::t('handoff-by-roogul', 'Discount deleted.'));
        return $this->redirect(UrlHelper::cpUrl('handoff-by-roogul/discounts'));
    }
}
