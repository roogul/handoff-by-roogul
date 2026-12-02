<?php

declare(strict_types=1);

namespace roogul\handoff\controllers;

use Craft;
use craft\web\Controller;
use roogul\handoff\domain\Money;
use roogul\handoff\domain\RateLimit;
use roogul\handoff\domain\ThanksGate;
use roogul\handoff\elements\Order;
use roogul\handoff\Plugin;
use roogul\handoff\web\OrderPresenter;
use yii\web\ForbiddenHttpException;
use yii\web\NotFoundHttpException;
use yii\web\Response;

class OrdersController extends Controller
{
    protected array|bool|int $allowAnonymous = ['thanks', 'status', 'view', 'resend', 'resend-form', 'not-found'];

    public function actionNotFound(): never
    {
        throw new NotFoundHttpException();
    }

    public function actionIndex(): Response
    {
        $this->requireCpRequest();
        $this->requireOrderView();

        return $this->renderTemplate('handoff-by-roogul/orders/index', [
            'title' => Craft::t('handoff-by-roogul', 'Orders'),
            'elementType' => Order::class,
            'selectedSubnavItem' => 'orders',
        ]);
    }

    public function actionEdit(int $orderId): Response
    {
        $this->requireCpRequest();
        $this->requireOrderView();
        $order = Order::find()->id($orderId)->status(null)->one();
        if (!$order instanceof Order) {
            throw new NotFoundHttpException('Order not found.');
        }

        $settings = Plugin::getInstance()->getSettings();
        return $this->renderTemplate('handoff-by-roogul/orders/edit', [
            'title' => $order->reference,
            'order' => $order,
            'lines' => (new OrderPresenter())->lines($order, 'none', ''),
            'selectedSubnavItem' => 'orders',
            'canManage' => $this->canManage(),
            'adEvents' => Plugin::getInstance()->ads->eventsForOrder((int)$order->id),
            'adsEnabled' => Plugin::getInstance()->ads->isEnabled(),
            'stripePaymentUrl' => \roogul\handoff\stripe\DashboardLinks::payment(
                $order->stripePaymentIntentId,
                $settings->keyMode(),
            ),
            'total' => Money::format((int)$order->amountTotal, (string)$order->currency),
            'subtotal' => Money::format((int)$order->amountSubtotal, (string)$order->currency),
            'tax' => Money::format((int)$order->amountTax, (string)$order->currency),
        ]);
    }

    public function actionThanks(): Response
    {
        $sessionId = (string)$this->request->getQueryParam('session_id', '');
        if ($sessionId !== '') {
            // Only removes the entries this checkout bought. Unknown session IDs are a no-op.
            Plugin::getInstance()->cart->forgetCheckout($sessionId);
        }
        $order = $sessionId !== '' ? Plugin::getInstance()->orders->findBySessionId($sessionId) : null;
        $state = 'missing';
        if ($sessionId !== '') {
            $state = 'pending';
        }
        if ($order instanceof Order) {
            $state = $order->needsReview ? 'review' : 'ready';
        }

        // Short-lived HMAC gate — Stripe session_id is never a download credential.
        $gate = $order instanceof Order && ($state === 'ready' || $state === 'review')
            ? ThanksGate::issue((int)$order->id)
            : '';

        $settings = Plugin::getInstance()->getSettings();
        $presenter = new OrderPresenter();
        return Plugin::getInstance()->renderStorefront($settings->successTemplate, 'handoff-by-roogul/thanks', [
            'sessionId' => $sessionId,
            'state' => $state,
            'order' => $order,
            'lines' => $order instanceof Order && $gate !== ''
                ? $presenter->lines($order, 'thanks', $gate)
                : [],
            'summary' => $order instanceof Order ? $presenter->summary($order) : null,
            'statusUrl' => \craft\helpers\UrlHelper::actionUrl('handoff-by-roogul/orders/status', ['session_id' => $sessionId]),
            'resendUrl' => Plugin::getInstance()->storefrontUrl('resend'),
            'siteName' => Craft::$app->getSites()->getCurrentSite()->name,
        ]);
    }

    public function actionStatus(): Response
    {
        $this->response->getHeaders()->set('Cache-Control', 'private, no-store');
        if (!RateLimit::allowClient('status', 40, 60)) {
            $this->response->setStatusCode(429);
            return $this->asJson(['state' => 'pending']);
        }
        $sessionId = (string)$this->request->getQueryParam('session_id', '');
        if ($sessionId === '') {
            return $this->asJson(['state' => 'missing']);
        }
        $order = Plugin::getInstance()->orders->findBySessionId($sessionId);
        if (!$order instanceof Order) {
            return $this->asJson(['state' => 'pending']);
        }

        return $this->asJson(['state' => $order->needsReview ? 'review' : 'ready']);
    }

    public function actionView(string $token): Response
    {
        $order = Plugin::getInstance()->orders->findByAccessToken($token);
        if (!$order instanceof Order) {
            throw new NotFoundHttpException('Order not found.');
        }

        $presenter = new OrderPresenter();
        return Plugin::getInstance()->renderStorefront('handoff/order', 'handoff-by-roogul/order', [
            'order' => $order,
            'lines' => $presenter->lines($order, 'access', $token),
            'summary' => $presenter->summary($order),
            'token' => $token,
            'siteName' => Craft::$app->getSites()->getCurrentSite()->name,
            'resendUrl' => Plugin::getInstance()->storefrontUrl('resend'),
        ]);
    }

    public function actionResendForm(): Response
    {
        return Plugin::getInstance()->renderStorefront('handoff/resend', 'handoff-by-roogul/resend', [
            'siteName' => Craft::$app->getSites()->getCurrentSite()->name,
        ]);
    }

    public function actionResend(): Response
    {
        $this->requirePostRequest();
        $email = (string)$this->request->getRequiredBodyParam('email');
        if (!filter_var(trim($email), FILTER_VALIDATE_EMAIL)) {
            Craft::$app->getSession()->setError(Craft::t('handoff-by-roogul', 'Enter a valid email address, like name@example.com.'));
            return $this->redirectToPostedUrl();
        }

        $reference = trim((string)$this->request->getBodyParam('reference', ''));
        Plugin::getInstance()->orders->resendForEmail($email, $reference !== '' ? $reference : null);
        Craft::$app->getSession()->setNotice(Plugin::getInstance()->mailer->resendMessage());

        return $this->redirectToPostedUrl();
    }

    private function requireOrderView(): void
    {
        $user = Craft::$app->getUser()->getIdentity();
        if ($user === null || (!$user->can('handoff-by-roogul:viewOrders') && !$user->can('handoff-by-roogul:manageOrders'))) {
            throw new ForbiddenHttpException('User is not permitted to view orders.');
        }
    }

    private function canManage(): bool
    {
        $user = Craft::$app->getUser()->getIdentity();

        return $user !== null && $user->can('handoff-by-roogul:manageOrders');
    }
}
