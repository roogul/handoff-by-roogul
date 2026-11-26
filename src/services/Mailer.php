<?php

declare(strict_types=1);

namespace roogul\handoff\services;

use Craft;
use craft\base\Component;
use craft\helpers\App;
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

    public function deliverOrderEmail(int $orderId, bool $resend, bool $rotate): void
    {
        $order = Order::find()->id($orderId)->status(null)->one();
        if (!$order instanceof Order || $order->email === null || $order->email === '') {
            return;
        }

        $settings = Plugin::getInstance()->getSettings();
        $links = Plugin::getInstance()->downloads->issueLinks(
            $order,
            $resend && $settings->resetExpiryOnResend,
            $rotate,
        );
        $this->sendOrderEmail($orderId, $order->email, $resend, $links['orderUrl'], $links['files']);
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
        }
    }

    public function queueAdminAlert(string $subject, string $message, ?int $orderId, string $kind = 'alert'): void
    {
        Craft::$app->getQueue()->push(new SendAdminAlertJob([
            'subject' => $subject,
            'message' => $message,
            'orderId' => $orderId,
            'kind' => $kind,
        ]));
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
