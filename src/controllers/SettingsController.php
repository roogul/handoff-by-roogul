<?php

declare(strict_types=1);

namespace roogul\handoff\controllers;

use Craft;
use craft\helpers\UrlHelper;
use craft\web\Controller;
use roogul\handoff\domain\GhlAccounts;
use roogul\handoff\domain\SetupReadiness;
use roogul\handoff\models\Settings;
use roogul\handoff\Plugin;
use yii\web\Response;

class SettingsController extends Controller
{
    public function actionEdit(?string $tab = null): Response
    {
        $this->requireCpRequest();
        $this->requirePermission('handoff-by-roogul:manageSettings');
        $readiness = Plugin::getInstance()->health->readiness();
        $tab = $this->normalizeTab($tab, $readiness['complete']);
        $settings = Plugin::getInstance()->getSettings();
        $volumes = Craft::$app->getVolumes()->getAllVolumes();

        return $this->renderTemplate('handoff-by-roogul/settings/index', [
            'settings' => $settings,
            'selectedTab' => $tab,
            'tabs' => $this->tabs(),
            'volumes' => $volumes,
            'selectedSubnavItem' => 'settings',
            'webhookUrl' => $readiness['webhookUrl'],
            'webhookEvents' => $readiness['webhookEvents'],
            'mode' => $settings->keyMode(),
            'health' => $tab === 'health' ? Plugin::getInstance()->health->snapshot() : null,
            'readiness' => $tab === 'setup' ? $readiness : null,
            'fullPageForm' => !in_array($tab, ['health', 'setup'], true),
        ]);
    }

    public function actionSave(): Response
    {
        $this->requireCpRequest();
        $this->requirePostRequest();
        $this->requirePermission('handoff-by-roogul:manageSettings');

        $plugin = Plugin::getInstance();
        /** @var Settings $settings */
        $settings = $plugin->getSettings();
        $posted = $this->request->getBodyParam('settings', []);
        if (!is_array($posted)) {
            $posted = [];
        }
        $tab = (string)$this->request->getBodyParam('tab', 'stripe');
        if ($tab === 'checkout') {
            $posted['allowPromotionCodes'] = (bool)($posted['allowPromotionCodes'] ?? false);
            $posted['cartOfferStep'] = (bool)($posted['cartOfferStep'] ?? false);
            $posted['abandonedCheckoutEnabled'] = (bool)($posted['abandonedCheckoutEnabled'] ?? false);
            if (isset($posted['checkoutSessionExpiryMinutes']) && $posted['checkoutSessionExpiryMinutes'] !== '') {
                $posted['checkoutSessionExpiryMinutes'] = (int)$posted['checkoutSessionExpiryMinutes'];
            }
        }
        if ($tab === 'downloads') {
            $posted['resetExpiryOnResend'] = (bool)($posted['resetExpiryOnResend'] ?? false);
            $posted['pdfWatermarkEnabled'] = (bool)($posted['pdfWatermarkEnabled'] ?? false);
        }
        if ($tab === 'crm') {
            $posted['crmBrevoEnabled'] = (bool)($posted['crmBrevoEnabled'] ?? false);
            $posted['crmGhlEnabled'] = (bool)($posted['crmGhlEnabled'] ?? false);
            $posted['crmCollectMarketingConsent'] = (bool)($posted['crmCollectMarketingConsent'] ?? false);
            $posted['crmRequireMarketingConsent'] = (bool)($posted['crmRequireMarketingConsent'] ?? false);
            $posted['crmGhlAccounts'] = GhlAccounts::fromPosted($posted['crmGhlAccounts'] ?? []);
        }
        if ($tab === 'ads') {
            $posted['adsMetaEnabled'] = (bool)($posted['adsMetaEnabled'] ?? false);
            $posted['adsGa4Enabled'] = (bool)($posted['adsGa4Enabled'] ?? false);
        }
        if (isset($posted['defaultDownloadLimit'])) {
            $posted['defaultDownloadLimit'] = (int)$posted['defaultDownloadLimit'];
        }
        if (isset($posted['defaultDownloadExpiryDays'])) {
            $posted['defaultDownloadExpiryDays'] = (int)$posted['defaultDownloadExpiryDays'];
        }
        if (isset($posted['orderReferenceStart']) && $posted['orderReferenceStart'] !== '') {
            $posted['orderReferenceStart'] = (int)$posted['orderReferenceStart'];
        }
        if (isset($posted['orderReferencePadLength']) && $posted['orderReferencePadLength'] !== '') {
            $posted['orderReferencePadLength'] = (int)$posted['orderReferencePadLength'];
        }
        $settings->setAttributes($posted, false);

        if (!$settings->validate() || !Craft::$app->getPlugins()->savePluginSettings($plugin, $settings->toArray())) {
            Craft::$app->getSession()->setError(Craft::t('handoff-by-roogul', 'Couldn’t save settings.'));
            return $this->renderTemplate('handoff-by-roogul/settings/index', [
                'settings' => $settings,
                'selectedTab' => $this->normalizeTab((string)$this->request->getBodyParam('tab', 'stripe'), true),
                'tabs' => $this->tabs(),
                'volumes' => Craft::$app->getVolumes()->getAllVolumes(),
                'selectedSubnavItem' => 'settings',
                'webhookUrl' => UrlHelper::siteUrl('handoff-by-roogul/webhook'),
                'webhookEvents' => SetupReadiness::requiredWebhookEvents(),
                'mode' => $settings->keyMode(),
                'health' => null,
                'readiness' => null,
                'fullPageForm' => true,
            ]);
        }

        Craft::$app->getSession()->setNotice(Craft::t('handoff-by-roogul', 'Settings saved.'));
        $tab = (string)$this->request->getBodyParam('tab', 'stripe');

        return $this->redirect(UrlHelper::cpUrl('handoff-by-roogul/settings/' . $this->normalizeTab($tab, true)));
    }

    public function actionTestConnection(): Response
    {
        $this->requireCpRequest();
        $this->requirePostRequest();
        $this->requirePermission('handoff-by-roogul:manageSettings');
        $this->requireAcceptsJson();

        return $this->asJson(Plugin::getInstance()->health->probe(false));
    }

    /** @return array<string, array{label: string, url: string}> */
    private function tabs(): array
    {
        $tabs = [
            'setup' => 'Setup',
            'stripe' => 'Stripe',
            'checkout' => 'Checkout',
            'downloads' => 'Downloads',
            'consent' => 'Consent',
            'emails' => 'Emails',
            'crm' => 'CRM',
            'ads' => 'Ads',
            'health' => 'Health',
        ];
        $out = [];
        foreach ($tabs as $id => $label) {
            $out[$id] = [
                'label' => Craft::t('handoff-by-roogul', $label),
                'url' => UrlHelper::cpUrl('handoff-by-roogul/settings/' . $id),
            ];
        }

        return $out;
    }

    private function normalizeTab(?string $tab, bool $setupComplete = false): string
    {
        $allowed = ['setup', 'stripe', 'checkout', 'downloads', 'consent', 'emails', 'crm', 'ads', 'health'];
        if ($tab !== null && in_array($tab, $allowed, true)) {
            return $tab;
        }

        return $setupComplete ? 'stripe' : 'setup';
    }
}
