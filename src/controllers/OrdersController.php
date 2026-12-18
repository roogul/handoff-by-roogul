<?php

declare(strict_types=1);

namespace roogul\handoff\controllers;

use Craft;
use craft\web\Controller;
use roogul\handoff\domain\Money;
use roogul\handoff\domain\RateLimit;
use roogul\handoff\domain\Secret;
use roogul\handoff\domain\ThanksAccess;
use roogul\handoff\domain\ThanksGate;
use roogul\handoff\domain\Token;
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
        $plugin = Plugin::getInstance();

        return $this->renderTemplate('handoff-by-roogul/orders/edit', [
            'title' => $order->reference,
            'order' => $order,
            'lines' => (new OrderPresenter())->lines($order, 'none', ''),
            'selectedSubnavItem' => 'orders',
            'canManage' => $this->canManage(),
            'orderUrl' => $this->buyerOrderUrl($order),
            'adEvents' => $plugin->ads->eventsForOrder((int)$order->id),
            'adsEnabled' => $plugin->ads->isEnabled(),
            'stripePaymentUrl' => \roogul\handoff\stripe\DashboardLinks::payment(
                $order->stripePaymentIntentId,
                $settings->keyMode(),
            ),
            'total' => Money::format((int)$order->amountTotal, (string)$order->currency),
            'subtotal' => Money::format((int)$order->amountSubtotal, (string)$order->currency),
            'tax' => Money::format((int)$order->amountTax, (string)$order->currency),
        ]);
    }

    /** Buyer magic-link order page, when the sealed access token is still readable. */
    private function buyerOrderUrl(Order $order): ?string
    {
        $token = Secret::open($order->accessTokenCipher);
        if ($token === null || !Token::matches((string)$order->accessTokenHash, $token)) {
            return null;
        }

        return Plugin::getInstance()->storefrontUrl('orders/' . $token);
    }

    public function actionThanks(): Response
    {
        $sessionId = $this->checkoutSessionIdParam();
        $decidedAt = null;
        $limited = $sessionId !== '' && !RateLimit::allowClient('thanks', 120, 60, $decidedAt);
        // Refused hits aren't counted, so the bucket frees up exactly when its window ends.
        // The decision's own clock: a fresh time() could fall in the next window and say 60s
        // when the wait is 1s.
        $retryAfter = $limited ? RateLimit::secondsUntilReset(60, $decidedAt ?? time()) : 0;
        $claimedAt = null;
        if ($sessionId !== '') {
            // Session-only work, so it runs even when rate-limited: the claim is kept and the
            // purchased items leave the cart.
            $cart = Plugin::getInstance()->cart;
            // Read the claim before forgetCheckout() drops the pending-checkout record it relies on.
            $claimedAt = $cart->claimThanks($sessionId);
            // Only removes the entries this checkout bought. Unknown session IDs are a no-op.
            $cart->forgetCheckout($sessionId);
        }

        $order = $sessionId !== '' && !$limited ? Plugin::getInstance()->orders->findBySessionId($sessionId) : null;
        if ($sessionId === '') {
            $view = ['state' => 'missing', 'gateTtl' => 0];
        } elseif ($limited) {
            // Show the processing state. The page waits for `retryAfter`, then reloads once.
            $view = ['state' => 'pending', 'gateTtl' => 0];
        } else {
            // A session ID alone (from history, logs or analytics) is not proof of ownership once
            // the order is old; ThanksAccess sends that visitor to the emailed links instead.
            $view = ThanksAccess::view(
                $order instanceof Order,
                $claimedAt,
                $order?->dateCreated?->getTimestamp(),
                (bool)$order?->needsReview,
                $order?->reviewReason,
                time(),
            );
        }
        if ($view['state'] === 'missing') {
            $order = null;
        }

        // Short-lived HMAC gate, never outliving this visitor's access. Only ready orders get one.
        $gate = $order instanceof Order && $view['gateTtl'] > 0
            ? ThanksGate::issue((int)$order->id, $view['gateTtl'])
            : '';

        $this->response->getHeaders()->set('Referrer-Policy', 'no-referrer');
        if ($limited) {
            $this->response->getHeaders()->set('Retry-After', (string)$retryAfter);
        }
        $settings = Plugin::getInstance()->getSettings();
        $presenter = new OrderPresenter();
        return Plugin::getInstance()->renderStorefront($settings->successTemplate, 'handoff-by-roogul/thanks', [
            'sessionId' => $sessionId,
            'state' => $view['state'],
            // Seconds until this page may be loaded again (rate-limited), otherwise 0.
            'retryAfter' => $retryAfter,
            'order' => $order,
            'lines' => $order instanceof Order && $gate !== ''
                ? $presenter->lines($order, 'thanks', $gate)
                : [],
            'summary' => $order instanceof Order ? $presenter->summary($order) : null,
            'statusUrl' => \craft\helpers\UrlHelper::actionUrl('handoff-by-roogul/orders/status', ['session_id' => $sessionId]),
            'resendUrl' => Plugin::getInstance()->storefrontUrl('resend'),
            'siteName' => Craft::$app->getSites()->getCurrentSite()->name,
        ], $limited ? 429 : 200);
    }

    public function actionStatus(): Response
    {
        $this->response->getHeaders()->set('Cache-Control', 'private, no-store');
        // Each buyer polls every 2s for up to 30s, so allow several buyers behind one shared IP.
        if (!RateLimit::allowClient('status', 120, 60)) {
            $this->response->setStatusCode(429);
            return $this->asJson(['state' => 'pending']);
        }
        $sessionId = $this->checkoutSessionIdParam();
        if ($sessionId === '') {
            return $this->asJson(['state' => 'missing']);
        }
        $order = Plugin::getInstance()->orders->findBySessionId($sessionId);
        $view = ThanksAccess::view(
            $order instanceof Order,
            Plugin::getInstance()->cart->thanksClaimedAt($sessionId),
            $order?->dateCreated?->getTimestamp(),
            (bool)$order?->needsReview,
            $order?->reviewReason,
            time(),
        );

        return $this->asJson(['state' => $view['state']]);
    }

    public function actionView(string $token): Response
    {
        $order = Plugin::getInstance()->orders->findByAccessToken($token);
        if (!$order instanceof Order) {
            throw new NotFoundHttpException('Order not found.');
        }

        // The URL holds the order's access token.
        $this->response->getHeaders()->set('Referrer-Policy', 'no-referrer');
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

    /** The session_id query param when it looks like a Stripe Checkout Session ID, otherwise ''. */
    private function checkoutSessionIdParam(): string
    {
        $value = $this->request->getQueryParam('session_id', '');

        return is_string($value) && ThanksAccess::isCheckoutSessionId($value) ? $value : '';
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
