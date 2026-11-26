<?php

declare(strict_types=1);

namespace roogul\handoff\models;

use Craft;
use craft\base\Model;
use craft\helpers\App;
use craft\models\Volume;
use roogul\handoff\domain\ConsentCopy;

class Settings extends Model
{
    public string $stripeSecretKey = '$STRIPE_SECRET_KEY';
    public string $stripeWebhookSecret = '$STRIPE_WEBHOOK_SECRET';
    public string $currency = 'GBP';
    public string $taxBehavior = 'inclusive';
    public bool $allowPromotionCodes = true;
    /** Show the upsell offer step before checkout when buyers check out from the cart. */
    public bool $cartOfferStep = true;
    public string $successTemplate = 'handoff/thanks';
    public ?string $privateVolumeUid = null;
    public int $defaultDownloadLimit = 5;
    public int $defaultDownloadExpiryDays = 30;
    public string $partialRefundBehavior = 'keep';
    public bool $resetExpiryOnResend = false;
    public string $consentText = ConsentCopy::DEFAULT_TEXT;
    /** Terms acceptance shown when a checkout contains sessions instead of downloads. */
    public string $sessionConsentText = ConsentCopy::SESSION_TEXT;
    public int $consentTextVersion = 1;
    public ?string $emailFromName = null;
    public ?string $emailFromAddress = null;
    public string $adminAlertRecipients = '';

    public bool $crmBrevoEnabled = false;
    public string $crmBrevoApiKey = '$BREVO_API_KEY';
    public string $crmBrevoListIds = '';

    public bool $crmGhlEnabled = false;
    public string $crmGhlAccessToken = '$GHL_ACCESS_TOKEN';
    public string $crmGhlLocationId = '';
    public string $crmGhlTags = '';
    public bool $crmGhlCreateOpportunity = false;
    public string $crmGhlPipelineId = '';
    public string $crmGhlPipelineStageId = '';

    public bool $crmCollectMarketingConsent = false;
    public bool $crmRequireMarketingConsent = true;
    public string $crmMarketingConsentLabel = 'Email me about related products';

    public function rules(): array
    {
        return [
            [['stripeSecretKey', 'stripeWebhookSecret'], 'required'],
            [['stripeSecretKey', 'stripeWebhookSecret'], 'validateEnvReference'],
            [['currency'], 'required'],
            [['currency'], 'match', 'pattern' => '/^[A-Za-z]{3}$/'],
            [['taxBehavior'], 'in', 'range' => ['inclusive', 'exclusive']],
            [['partialRefundBehavior'], 'in', 'range' => ['keep', 'revoke']],
            [[
                'allowPromotionCodes',
                'cartOfferStep',
                'resetExpiryOnResend',
                'crmBrevoEnabled',
                'crmGhlEnabled',
                'crmGhlCreateOpportunity',
                'crmCollectMarketingConsent',
                'crmRequireMarketingConsent',
            ], 'boolean'],
            [['defaultDownloadLimit', 'defaultDownloadExpiryDays', 'consentTextVersion'], 'integer', 'min' => 1],
            [['successTemplate', 'consentText'], 'required'],
            [['consentText'], 'string', 'max' => 1000],
            [['sessionConsentText'], 'required'],
            [['sessionConsentText'], 'string', 'max' => 1000],
            [['crmMarketingConsentLabel'], 'required', 'when' => fn(self $m) => $m->crmCollectMarketingConsent],
            [['crmMarketingConsentLabel'], 'string', 'max' => 120],
            [[
                'successTemplate',
                'emailFromName',
                'adminAlertRecipients',
                'privateVolumeUid',
                'crmBrevoApiKey',
                'crmBrevoListIds',
                'crmGhlAccessToken',
                'crmGhlLocationId',
                'crmGhlTags',
                'crmGhlPipelineId',
                'crmGhlPipelineStageId',
                'crmMarketingConsentLabel',
            ], 'string'],
            [['emailFromAddress'], 'email', 'skipOnEmpty' => true],
            [['privateVolumeUid'], 'validatePrivateVolume'],
            [['adminAlertRecipients'], 'validateRecipients'],
            [['crmBrevoApiKey'], 'validateOptionalEnvReference', 'when' => fn(self $m) => $m->crmBrevoEnabled],
            [['crmGhlAccessToken'], 'validateOptionalEnvReference', 'when' => fn(self $m) => $m->crmGhlEnabled],
            [['crmBrevoListIds'], 'validateBrevoListIds'],
            [['crmGhlLocationId'], 'required', 'when' => fn(self $m) => $m->crmGhlEnabled, 'message' => 'A GoHighLevel location ID is required when GHL is enabled.'],
            [['crmGhlPipelineId'], 'required', 'when' => fn(self $m) => $m->crmGhlEnabled && $m->crmGhlCreateOpportunity, 'message' => 'A pipeline ID is required when opportunities are enabled.'],
        ];
    }

    public function validateEnvReference(string $attribute): void
    {
        $value = trim((string)$this->$attribute);
        if (!preg_match('/^\$[A-Z][A-Z0-9_]*$/', $value)) {
            $this->addError($attribute, Craft::t('handoff-by-roogul', 'Use an environment variable such as $STRIPE_SECRET_KEY. Raw secrets are not stored.'));
        }
    }

    public function validateOptionalEnvReference(string $attribute): void
    {
        $value = trim((string)$this->$attribute);
        if ($value === '') {
            $this->addError($attribute, Craft::t('handoff-by-roogul', 'Set an environment variable reference such as $BREVO_API_KEY.'));
            return;
        }
        $this->validateEnvReference($attribute);
    }

    public function validateBrevoListIds(string $attribute): void
    {
        foreach ($this->crmBrevoListIdList() as $id) {
            if ($id < 1) {
                $this->addError($attribute, Craft::t('handoff-by-roogul', 'Brevo list IDs must be positive integers, comma-separated.'));
                return;
            }
        }
        $raw = trim($this->crmBrevoListIds);
        if ($raw === '') {
            return;
        }
        foreach (preg_split('/\s*,\s*/', $raw) ?: [] as $part) {
            if ($part !== '' && !ctype_digit($part)) {
                $this->addError($attribute, Craft::t('handoff-by-roogul', 'Brevo list IDs must be positive integers, comma-separated.'));
                return;
            }
        }
    }

    public function validatePrivateVolume(string $attribute): void
    {
        $uid = trim((string)$this->privateVolumeUid);
        if ($uid === '') {
            $this->privateVolumeUid = null;
            return;
        }

        $volume = Craft::$app->getVolumes()->getVolumeByUid($uid);
        if ($volume === null) {
            $this->addError($attribute, Craft::t('handoff-by-roogul', 'That volume no longer exists.'));
            return;
        }

        $fs = $volume->getFs();
        $hasUrls = isset($fs->hasUrls) && $fs->hasUrls;
        if ($hasUrls) {
            $this->addError($attribute, Craft::t('handoff-by-roogul', 'Choose a volume whose filesystem has no public URLs.'));
        }
    }

    public function validateRecipients(string $attribute): void
    {
        foreach ($this->recipientList() as $email) {
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $this->addError($attribute, Craft::t('handoff-by-roogul', '“{email}” is not an email address.', ['email' => $email]));
            }
        }
    }

    public function beforeValidate(): bool
    {
        $this->currency = strtoupper(trim($this->currency));
        $this->stripeSecretKey = trim($this->stripeSecretKey);
        $this->stripeWebhookSecret = trim($this->stripeWebhookSecret);
        $this->consentText = trim($this->consentText);
        $this->sessionConsentText = trim($this->sessionConsentText);
        $this->successTemplate = trim($this->successTemplate);
        $this->emailFromName = $this->blankToNull($this->emailFromName);
        $this->emailFromAddress = $this->blankToNull($this->emailFromAddress);
        $this->privateVolumeUid = $this->blankToNull($this->privateVolumeUid);
        $this->crmBrevoApiKey = trim($this->crmBrevoApiKey);
        $this->crmBrevoListIds = trim($this->crmBrevoListIds);
        $this->crmGhlAccessToken = trim($this->crmGhlAccessToken);
        $this->crmGhlLocationId = trim($this->crmGhlLocationId);
        $this->crmGhlTags = trim($this->crmGhlTags);
        $this->crmGhlPipelineId = trim($this->crmGhlPipelineId);
        $this->crmGhlPipelineStageId = trim($this->crmGhlPipelineStageId);
        $this->crmMarketingConsentLabel = trim($this->crmMarketingConsentLabel);
        if ($this->crmMarketingConsentLabel === '') {
            $this->crmMarketingConsentLabel = 'Email me about related products';
        }

        return parent::beforeValidate();
    }

    public function parsedSecretKey(): ?string
    {
        return $this->parsedEnv($this->stripeSecretKey);
    }

    public function parsedWebhookSecret(): ?string
    {
        return $this->parsedEnv($this->stripeWebhookSecret);
    }

    public function parsedCrmBrevoApiKey(): ?string
    {
        return $this->parsedEnv($this->crmBrevoApiKey);
    }

    public function parsedCrmGhlAccessToken(): ?string
    {
        return $this->parsedEnv($this->crmGhlAccessToken);
    }

    public function keyMode(): string
    {
        $key = $this->parsedSecretKey() ?? '';
        if (str_starts_with($key, 'sk_live_') || str_starts_with($key, 'rk_live_')) {
            return 'live';
        }
        if (str_starts_with($key, 'sk_test_') || str_starts_with($key, 'rk_test_')) {
            return 'test';
        }

        return 'unknown';
    }

    public function getPrivateVolume(): ?Volume
    {
        if (!$this->privateVolumeUid) {
            return null;
        }

        return Craft::$app->getVolumes()->getVolumeByUid($this->privateVolumeUid);
    }

    /** @return list<string> */
    public function recipientList(): array
    {
        $parts = preg_split('/\s*,\s*/', trim($this->adminAlertRecipients)) ?: [];

        return array_values(array_filter($parts, static fn(string $part) => $part !== ''));
    }

    /** @return list<int> */
    public function crmBrevoListIdList(): array
    {
        $parts = preg_split('/\s*,\s*/', trim($this->crmBrevoListIds)) ?: [];
        $ids = [];
        foreach ($parts as $part) {
            if ($part !== '' && ctype_digit($part)) {
                $ids[] = (int)$part;
            }
        }

        return array_values(array_unique($ids));
    }

    /** @return list<string> */
    public function crmGhlTagList(): array
    {
        $parts = preg_split('/\s*,\s*/', trim($this->crmGhlTags)) ?: [];

        return array_values(array_filter($parts, static fn(string $part) => $part !== ''));
    }

    public function blankToNull(?string $value): ?string
    {
        $value = trim((string)$value);

        return $value === '' ? null : $value;
    }

    private function parsedEnv(string $reference): ?string
    {
        $parsed = App::parseEnv($reference);

        return is_string($parsed) && $parsed !== '' ? $parsed : null;
    }
}
