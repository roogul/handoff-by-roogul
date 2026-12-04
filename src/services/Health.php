<?php

declare(strict_types=1);

namespace roogul\handoff\services;

use Craft;
use craft\base\Component;
use craft\elements\Entry;
use craft\helpers\UrlHelper;
use roogul\handoff\domain\SetupReadiness;
use roogul\handoff\fields\DigitalProductField;
use roogul\handoff\Plugin;
use roogul\handoff\records\ProductSyncRecord;
use roogul\handoff\records\WebhookEventRecord;
use roogul\handoff\stripe\StripeClientFactory;
use Throwable;

class Health extends Component
{
    /** @return array<string, mixed> */
    public function snapshot(): array
    {
        $last = WebhookEventRecord::find()->orderBy(['dateCreated' => SORT_DESC])->one();
        $errors = WebhookEventRecord::find()
            ->where(['not', ['error' => null]])
            ->andWhere(['not', ['error' => '']])
            ->orderBy(['dateUpdated' => SORT_DESC])
            ->limit(8)
            ->all();

        $syncErrors = [];
        foreach (ProductSyncRecord::find()->where(['syncStatus' => 'error'])->limit(20)->all() as $row) {
            $entry = Entry::find()->id((int)$row->entryId)->status(null)->site('*')->one();
            $syncErrors[] = [
                'entryId' => (int)$row->entryId,
                'title' => $entry->title ?? ('Entry ' . $row->entryId),
                'error' => (string)$row->syncError,
            ];
        }

        return [
            'lastWebhook' => $last,
            'webhookErrors' => $errors,
            'syncErrors' => $syncErrors,
            'staleTaxBehavior' => Plugin::getInstance()->products->staleTaxBehaviorCount(Plugin::getInstance()->products->currentTaxBehavior()),
            'stripe' => $this->cachedProbe(),
        ];
    }

    /**
     * @return array{
     *   complete: bool,
     *   steps: list<array{id: string, label: string, status: string, detail: string, actionUrl: ?string}>,
     *   webhookEvents: list<string>,
     *   webhookUrl: string,
     * }
     */
    public function readiness(): array
    {
        $settings = Plugin::getInstance()->getSettings();
        $probe = $this->cachedProbe();
        $volume = $settings->getPrivateVolume();
        $volumeOk = false;
        if ($volume !== null) {
            $fs = $volume->getFs();
            $volumeOk = !(isset($fs->hasUrls) && $fs->hasUrls);
        }

        $steps = SetupReadiness::steps([
            'secretKeyPresent' => $settings->parsedSecretKey() !== null,
            'webhookSecretPresent' => $settings->parsedWebhookSecret() !== null,
            'probeOk' => !empty($probe['ok']),
            'probeError' => $probe['error'] ?? null,
            'taxStatus' => $probe['taxStatus'] ?? null,
            'taxRegistrations' => (int)($probe['taxRegistrations'] ?? 0),
            'termsOfServiceUrl' => $probe['termsOfServiceUrl'] ?? null,
            'webhookReceived' => WebhookEventRecord::find()->exists(),
            'privateVolumeOk' => $volumeOk,
            'digitalProductFieldPresent' => $this->hasDigitalProductField(),
            'syncedProductPresent' => ProductSyncRecord::find()
                ->where(['syncStatus' => 'synced'])
                ->andWhere(['not', ['stripePriceId' => null]])
                ->andWhere(['not', ['stripePriceId' => '']])
                ->exists(),
        ], $this->readinessActionUrls());

        return [
            'complete' => SetupReadiness::isComplete($steps),
            'steps' => $steps,
            'webhookEvents' => SetupReadiness::requiredWebhookEvents(),
            'webhookUrl' => UrlHelper::siteUrl('handoff-by-roogul/webhook'),
        ];
    }

    public function isSetupComplete(): bool
    {
        return $this->readiness()['complete'];
    }

    private function hasDigitalProductField(): bool
    {
        foreach (Craft::$app->getFields()->getAllFields() as $field) {
            if ($field instanceof DigitalProductField) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, string> */
    private function readinessActionUrls(): array
    {
        $mode = Plugin::getInstance()->getSettings()->keyMode();
        $dashboard = $mode === 'live' ? 'https://dashboard.stripe.com' : 'https://dashboard.stripe.com/test';

        return [
            'secretKey' => UrlHelper::cpUrl('handoff-by-roogul/settings/stripe'),
            'webhookSecret' => UrlHelper::cpUrl('handoff-by-roogul/settings/stripe'),
            'webhookReceived' => $dashboard . '/webhooks',
            'stripeTax' => $dashboard . '/tax',
            'termsOfService' => $dashboard . '/settings/public',
            'privateVolume' => UrlHelper::cpUrl('handoff-by-roogul/settings/downloads'),
            'digitalProductField' => UrlHelper::cpUrl('settings/fields'),
            'syncedProduct' => UrlHelper::cpUrl('entries'),
        ];
    }

    /** @return array<string, mixed> */
    public function probe(bool $useCache = false): array
    {
        if ($useCache) {
            return $this->cachedProbe();
        }

        return $this->liveProbe();
    }

    /** @return array<string, mixed> */
    private function cachedProbe(): array
    {
        $cache = Craft::$app->getCache();
        $key = 'handoff-by-roogul:stripe-health:' . Plugin::getInstance()->getSettings()->keyMode();
        $cached = $cache->get($key);
        if (is_array($cached)) {
            return $cached;
        }
        $probe = $this->liveProbe();
        $cache->set($key, $probe, 300);

        return $probe;
    }

    /** @return array<string, mixed> */
    private function liveProbe(): array
    {
        $settings = Plugin::getInstance()->getSettings();
        $base = [
            'ok' => false,
            'mode' => $settings->keyMode(),
            'accountId' => null,
            'accountName' => null,
            'taxStatus' => null,
            'taxRegistrations' => 0,
            'termsOfServiceUrl' => null,
            'error' => null,
        ];
        $secret = $settings->parsedSecretKey();
        if ($secret === null) {
            $base['error'] = 'The Stripe secret key environment variable is empty.';
            return $base;
        }

        try {
            $client = (new StripeClientFactory())->make($secret);
            $account = $client->accounts->retrieve();
            $tax = $client->tax->settings->retrieve();
            $registrations = $client->tax->registrations->all(['status' => 'active', 'limit' => 20]);
            $profile = $account->business_profile ?? null;
            $name = $account->settings->dashboard->display_name ?? $profile->name ?? null;
            $base['ok'] = true;
            $base['accountId'] = $account->id ?? null;
            $base['accountName'] = $name;
            $base['taxStatus'] = $tax->status ?? null;
            $base['taxRegistrations'] = isset($registrations->data) ? count($registrations->data) : 0;
            $base['termsOfServiceUrl'] = $profile->terms_of_service_url ?? null;
        } catch (Throwable $e) {
            $base['error'] = $e->getMessage();
        }

        return $base;
    }
}
