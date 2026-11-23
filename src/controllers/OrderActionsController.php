<?php

declare(strict_types=1);

namespace roogul\handoff\controllers;

use Craft;
use craft\web\Controller;
use roogul\handoff\elements\Order;
use roogul\handoff\Plugin;
use yii\web\NotFoundHttpException;
use yii\web\Response;

class OrderActionsController extends Controller
{
    public function actionResend(): Response
    {
        $this->requireCpRequest();
        $this->requirePostRequest();
        $this->requirePermission('handoff-by-roogul:manageOrders');
        $order = $this->order();
        // CP resend intentionally rotates tokens (lost-link recovery).
        Plugin::getInstance()->mailer->queueOrderEmail((int)$order->id, true, true);
        Craft::$app->getSession()->setNotice(Craft::t('handoff-by-roogul', 'Delivery email queued.'));

        return $this->redirectToPostedUrl();
    }

    public function actionRevoke(): Response
    {
        $this->requireCpRequest();
        $this->requirePostRequest();
        $this->requirePermission('handoff-by-roogul:manageOrders');
        $order = $this->order();
        Plugin::getInstance()->downloads->revokeOrder((int)$order->id);
        Craft::$app->getSession()->setNotice(Craft::t('handoff-by-roogul', 'Downloads revoked.'));

        return $this->redirectToPostedUrl();
    }

    public function actionReset(): Response
    {
        $this->requireCpRequest();
        $this->requirePostRequest();
        $this->requirePermission('handoff-by-roogul:manageOrders');
        $order = $this->order();
        Plugin::getInstance()->downloads->resetCounts((int)$order->id);
        Craft::$app->getSession()->setNotice(Craft::t('handoff-by-roogul', 'Download counts reset.'));

        return $this->redirectToPostedUrl();
    }

    private function order(): Order
    {
        $id = (int)$this->request->getRequiredBodyParam('orderId');
        $order = Order::find()->id($id)->status(null)->one();
        if (!$order instanceof Order) {
            throw new NotFoundHttpException('Order not found.');
        }

        return $order;
    }
}
