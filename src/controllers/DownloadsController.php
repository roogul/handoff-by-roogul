<?php

declare(strict_types=1);

namespace roogul\handoff\controllers;

use craft\web\Controller;
use roogul\handoff\domain\RateLimit;
use roogul\handoff\errors\DownloadDeniedException;
use roogul\handoff\Plugin;
use yii\web\Response;

class DownloadsController extends Controller
{
    protected array|bool|int $allowAnonymous = ['token', 'order', 'thanks'];

    public function actionToken(string $token): Response
    {
        return $this->attempt(fn() => Plugin::getInstance()->downloads->responseForToken($token));
    }

    public function actionOrder(string $token, int $grantId): Response
    {
        return $this->attempt(fn() => Plugin::getInstance()->downloads->responseForOrderToken($token, $grantId));
    }

    public function actionThanks(string $gate, int $grantId): Response
    {
        return $this->attempt(fn() => Plugin::getInstance()->downloads->responseForThanksGate($gate, $grantId));
    }

    private function attempt(callable $callback): Response
    {
        if (!RateLimit::allowClient('download', 300, 600)) {
            return $this->denied('unknown', 429);
        }
        try {
            return $callback();
        } catch (DownloadDeniedException $e) {
            return $this->denied($e->reason, $e->statusCode);
        }
    }

    private function denied(string $reason, int $status): Response
    {
        $settings = Plugin::getInstance()->getSettings();
        $siteName = \Craft::$app->getSites()->getCurrentSite()->name;
        $explanations = [
            'expired' => \Craft::t(
                'handoff-by-roogul',
                'This download link has passed its expiry date. Contact {store} if you still need the file. We can resend your order email, but the expiry date stays the same.',
                ['store' => $siteName],
            ),
            'limit' => \Craft::t(
                'handoff-by-roogul',
                'You’ve used all the downloads for this file. Contact {store} if you need more. Resending your order email won’t reset the count.',
                ['store' => $siteName],
            ),
            'missing' => \Craft::t(
                'handoff-by-roogul',
                'We couldn’t find this file. The link may be incomplete, or the file may have moved. We can resend your order email with the full link.',
            ),
            'unknown' => \Craft::t(
                'handoff-by-roogul',
                'We couldn’t find this file. The link may be incomplete, or the file may have moved. We can resend your order email with the full link.',
            ),
            'revoked' => \Craft::t(
                'handoff-by-roogul',
                'This download is no longer available. Contact {store} if you still need the file.',
                ['store' => $siteName],
            ),
            'order' => \Craft::t(
                'handoff-by-roogul',
                'This download isn’t available for this order. Contact {store} if you need help.',
                ['store' => $siteName],
            ),
        ];

        // The URL holds a download token or thanks gate.
        $this->response->getHeaders()->set('Referrer-Policy', 'no-referrer');
        return Plugin::getInstance()->renderStorefront('handoff/download-denied', 'handoff-by-roogul/download-denied', [
            'reason' => $reason,
            'message' => $explanations[$reason] ?? $explanations['unknown'],
            'explanation' => $explanations[$reason] ?? $explanations['unknown'],
            'successTemplate' => $settings->successTemplate,
            'siteName' => $siteName,
        ], $status);
    }
}
