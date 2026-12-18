<?php

declare(strict_types=1);

namespace roogul\handoff\controllers;

use Craft;
use craft\web\Controller;
use roogul\handoff\elements\Order;
use roogul\handoff\errors\DownloadDeniedException;
use roogul\handoff\Plugin;
use yii\web\ForbiddenHttpException;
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

    public function actionUpdateEmail(): Response
    {
        $this->requireCpRequest();
        $this->requirePostRequest();
        $this->requirePermission('handoff-by-roogul:manageOrders');
        $order = $this->order();

        $email = strtolower(trim((string)$this->request->getRequiredBodyParam('email')));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            Craft::$app->getSession()->setError(Craft::t('handoff-by-roogul', 'Enter a valid email address, like name@example.com.'));

            return $this->redirectToPostedUrl();
        }

        if ($email === strtolower(trim((string)$order->email))) {
            Craft::$app->getSession()->setNotice(Craft::t('handoff-by-roogul', 'Email is unchanged.'));

            return $this->redirectToPostedUrl();
        }

        $order->email = $email;
        if (!Craft::$app->getElements()->saveElement($order, false)) {
            Craft::$app->getSession()->setError(Craft::t('handoff-by-roogul', 'Could not update the order email.'));

            return $this->redirectToPostedUrl();
        }

        Craft::$app->getSession()->setNotice(Craft::t('handoff-by-roogul', 'Order email updated.'));

        return $this->redirectToPostedUrl();
    }

    public function actionDownload(): Response
    {
        $this->requireCpRequest();
        $this->requireOrderView();

        $orderId = (int)$this->request->getRequiredQueryParam('orderId');
        $grantId = (int)$this->request->getRequiredQueryParam('grantId');
        $order = Order::find()->id($orderId)->status(null)->one();
        if (!$order instanceof Order) {
            throw new NotFoundHttpException('Order not found.');
        }

        try {
            return Plugin::getInstance()->downloads->responseForAdmin($orderId, $grantId);
        } catch (DownloadDeniedException $e) {
            throw new NotFoundHttpException('File not found.');
        }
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

    private function requireOrderView(): void
    {
        $user = Craft::$app->getUser()->getIdentity();
        if ($user === null || (!$user->can('handoff-by-roogul:viewOrders') && !$user->can('handoff-by-roogul:manageOrders'))) {
            throw new ForbiddenHttpException('User is not permitted to view orders.');
        }
    }
}
