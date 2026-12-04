<?php

declare(strict_types=1);

namespace roogul\handoff\services;

use Craft;
use craft\base\Component;
use craft\helpers\App;
use craft\helpers\Queue as QueueHelper;
use craft\helpers\UrlHelper;
use craft\web\View;
use roogul\handoff\domain\Money;
use roogul\handoff\domain\ResendResponse;
use roogul\handoff\elements\Order;
use roogul\handoff\jobs\SendAdminAlertJob;
use roogul\handoff\jobs\SendOrderEmailJob;
use roogul\handoff\Plugin;
use roogul\handoff\web\OrderPresenter;

class Mailer extends Component
{
    /**
     * Queues delivery without putting raw bearer tokens in the queue payload.
     * Public resend should pass $rotate = false so active links stay valid.
     */
    public function queueOrderEmail(int $orderId, bool $resend, bool $rotate = true): void
    {
        $order = Order::find()->id($orderId)->status(null)->one();
        if (!$order instanceof Order || $order->email === null || $order->email === '') {
            return;
        }

        Craft::$app->getQueue()->push(new SendOrderEmailJob([
            'orderId' => $orderId,
            'resend' => $resend,
            'rotate' => $rotate,
        ]));
    }

    /**
     * @param bool $linksIssued Set to true once the links are issued (rotated or recovered), so a
     *     caller that retries after a send failure knows not to rotate them again.
     */
    public function deliverOrderEmail(int $orderId, bool $resend, bool $rotate, bool &$linksIssued = false): void
    {
        $linksIssued = false;
        $order = Order::find()->id($orderId)->status(null)->one();
        if (!$order instanceof Order || $order->email === null || $order->email === '') {
            return;
        }

        // A first delivery never needs new links once some have been issued: a duplicate job
        // (a webhook retry after a crash) or a resend got there first. Reuse them, so the links
        // the buyer already has keep working.
        if (!$resend && $order->accessTokenCipher !== null && $order->accessTokenCipher !== '') {
            $rotate = false;
        }

        $settings = Plugin::getInstance()->getSettings();
        $links = Plugin::getInstance()->downloads->issueLinks(
            $order,
            $resend && $settings->resetExpiryOnResend,
            $rotate,
        );
        $linksIssued = true;
        $files = $links['files'];
        if (!$resend) {
            // Leave out downloads revoked since the order was placed (a partial refund under the
            // "revoke" setting, or a revoke in the control panel): their links would only fail.
            $revoked = [];
            foreach (Plugin::getInstance()->downloads->grantsForOrder($orderId) as $grant) {
                if ($grant['revokedAt'] !== null) {
                    $revoked[(int)$grant['id']] = true;
                }
            }
            if ($revoked !== []) {
                $files = array_values(array_filter($files, static fn(array $file) => !isset($revoked[(int)$file['grantId']])));
                if ($files === [] && (new OrderPresenter())->sessions($order) === []) {
                    Craft::info('Order ' . $order->reference . ': every download was revoked before delivery, so no email was sent.', __METHOD__);
                    return;
                }
            }
        }
        $this->sendOrderEmail($orderId, $order->email, $resend, $links['orderUrl'], $files);
    }

    public function sendOrderEmail(int $orderId, string $to, bool $resend, string $orderUrl, array $files): void
    {
        $order = Order::find()->id($orderId)->status(null)->one();
        if (!$order instanceof Order) {
            return;
        }

        $siteName = Craft::$app->getSites()->getSiteById((int)$order->purchaseSiteId)?->name
            ?? Craft::$app->getSites()->getPrimarySite()->name;
        $template = $resend ? 'handoff-by-roogul/_emails/resend' : 'handoff-by-roogul/_emails/delivery';
        $sessions = (new OrderPresenter())->sessions($order);
        // Session-only orders have no download links, so the subject should not promise any.
        $sessionOnly = $files === [] && $sessions !== [];
        if ($sessionOnly) {
            $subject = Craft::t('handoff-by-roogul', 'Your session details ({reference})', ['reference' => $order->reference]);
        } elseif ($resend) {
            $subject = Craft::t('handoff-by-roogul', 'Your download links ({reference})', ['reference' => $order->reference]);
        } else {
            $subject = Craft::t('handoff-by-roogul', 'Your downloads from {site} ({reference})', [
                'site' => $siteName,
                'reference' => $order->reference,
            ]);
        }

        $settings = Plugin::getInstance()->getSettings();
        $summary = (new OrderPresenter())->summary($order);
        $html = $this->render($template, [
            'order' => $order,
            'siteName' => $siteName,
            'orderUrl' => $orderUrl,
            'files' => $files,
            'sessions' => $sessions,
            'total' => Money::format((int)$order->amountTotal, (string)$order->currency),
            'summary' => $summary,
            'supportEmail' => $settings->emailFromAddress,
            'resend' => $resend,
            'logoUrl' => $this->logoUrl(),
        ]);

        $this->deliver($to, $subject, $html);

        if (!$resend) {
            // The customer email has already gone. A failure to queue this notice must not make
            // the delivery job think the customer email failed (and send it again).
            try {
                $this->queueAdminAlert(
                    Craft::t('handoff-by-roogul', 'New order {reference}', ['reference' => $order->reference]),
                    Craft::t(
                        'handoff-by-roogul',
                        'A new order has come in on {store}. The delivery email has gone to the customer.',
                        ['store' => $siteName],
                    ),
                    (int)$order->id,
                    'new-order',
                );
            } catch (\Throwable $e) {
                Craft::warning('Could not queue the new-order alert for order ' . $orderId . ': ' . $e->getMessage(), __METHOD__);
            }
        }
    }

    /** Admin notices run after customer deliveries (lower number = sooner; Craft's default is 1024). */
    public const ADMIN_ALERT_PRIORITY = 2048;

    public function queueAdminAlert(string $subject, string $message, ?int $orderId, string $kind = 'alert'): void
    {
        QueueHelper::push(new SendAdminAlertJob([
            'subject' => $subject,
            'message' => $message,
            'orderId' => $orderId,
            'kind' => $kind,
        ]), self::ADMIN_ALERT_PRIORITY);
    }

    public function sendAdminAlert(string $subject, string $message, ?int $orderId, string $kind = 'alert'): void
    {
        $settings = Plugin::getInstance()->getSettings();
        $recipients = $settings->recipientList();
        if ($recipients === []) {
            $system = App::parseEnv(App::mailSettings()->fromEmail);
            if (is_string($system) && $system !== '') {
                $recipients = [$system];
            }
        }
        if ($recipients === []) {
            Craft::warning('No admin alert recipient is configured.', __METHOD__);
            return;
        }

        $order = $orderId ? Order::find()->id($orderId)->status(null)->one() : null;
        $siteName = $order instanceof Order
            ? (Craft::$app->getSites()->getSiteById((int)$order->purchaseSiteId)?->name
                ?? Craft::$app->getSites()->getPrimarySite()->name)
            : Craft::$app->getSites()->getPrimarySite()->name;
        $html = $this->render('handoff-by-roogul/_emails/admin-alert', [
            'subject' => $subject,
            'message' => $message,
            'kind' => $kind,
            'failed' => $kind === 'delivery-failed',
            'errorMessage' => $kind === 'delivery-failed' ? $message : null,
            'summary' => $order instanceof Order ? (new OrderPresenter())->summary($order) : null,
            'siteName' => $siteName,
            'order' => $order instanceof Order ? $order : null,
            'orderCpUrl' => $order instanceof Order ? UrlHelper::cpUrl('handoff-by-roogul/orders/' . $order->id) : null,
            'logoUrl' => $this->logoUrl(),
        ]);

        foreach ($recipients as $recipient) {
            $this->deliver($recipient, $subject, $html);
        }
    }

    public function resendMessage(): string
    {
        return Craft::t('handoff-by-roogul', ResendResponse::MESSAGE);
    }

    /** @param array<string, mixed> $variables */
    private function render(string $template, array $variables): string
    {
        $view = Craft::$app->getView();
        $previous = $view->getTemplateMode();
        try {
            $view->setTemplateMode(View::TEMPLATE_MODE_SITE);
            if ($view->doesTemplateExist($template)) {
                return $view->renderTemplate($template, $variables);
            }
            $view->setTemplateMode(View::TEMPLATE_MODE_CP);
            return $view->renderTemplate($template, $variables);
        } finally {
            $view->setTemplateMode($previous);
        }
    }

    private function logoUrl(): ?string
    {
        $path = Plugin::getInstance()->getBasePath()
            . DIRECTORY_SEPARATOR . 'web'
            . DIRECTORY_SEPARATOR . 'assets'
            . DIRECTORY_SEPARATOR . 'storefront'
            . DIRECTORY_SEPARATOR . 'logo.png';
        if (!is_file($path)) {
            return null;
        }

        $published = Craft::$app->getAssetManager()->getPublishedUrl($path, true);
        if (!is_string($published) || $published === '') {
            return null;
        }

        return UrlHelper::url($published);
    }

    private function deliver(string $to, string $subject, string $html): void
    {
        $settings = Plugin::getInstance()->getSettings();
        $message = Craft::$app->getMailer()->compose()->setTo($to)->setSubject($subject)->setHtmlBody($html);
        if ($settings->emailFromAddress) {
            $message->setFrom([$settings->emailFromAddress => $settings->emailFromName ?: $settings->emailFromAddress]);
        }
        if (!$message->send()) {
            throw new \RuntimeException('Could not send email to ' . $to);
        }
    }
}
