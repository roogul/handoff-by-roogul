<?php

declare(strict_types=1);

namespace roogul\handoff\models;

use Craft;
use craft\base\Model;
use craft\helpers\App;
use craft\models\Volume;
use roogul\handoff\domain\ConsentCopy;
use roogul\handoff\domain\GhlAccounts;
use roogul\handoff\domain\Reference;
use roogul\handoff\domain\StorefrontRoutes;
use roogul\handoff\domain\WatermarkText;

class Settings extends Model
{
    public string $stripeSecretKey = '$STRIPE_SECRET_KEY';
    public string $stripeWebhookSecret = '$STRIPE_WEBHOOK_SECRET';
    public string $currency = 'GBP';
    public string $taxBehavior = 'inclusive';
    public bool $allowPromotionCodes = true;
    /** Show the upsell offer step before checkout when buyers check out from the cart. */
    public bool $cartOfferStep = true;
    /**
     * Minutes until a Stripe Checkout Session expires (30–1440). Zero keeps Stripe’s default (24 hours).
     * Expired sessions fire checkout.session.expired.
     */
    public int $checkoutSessionExpiryMinutes = 0;
    /** On checkout.session.expired, upsert the buyer in GoHighLevel and apply abandonedCheckoutGhlTags. */
    public bool $abandonedCheckoutEnabled = false;
    /** Comma-separated GoHighLevel tags applied when an abandoned Checkout Session expires. */
    public string $abandonedCheckoutGhlTags = '';
    /** Prefix prepended to new order references (e.g. RGL-, JP-, or blank). */
    public string $orderReferencePrefix = Reference::DEFAULT_PREFIX;
    /** 'random' (e.g. RGL-7K3F9Q) or 'incrementing' (e.g. RGL-0001). */
    public string $orderReferenceFormat = Reference::FORMAT_RANDOM;
    /** First number used when orderReferenceFormat is 'incrementing'. */
    public int $orderReferenceStart = 1;
    /** Minimum digits for incrementing order numbers (zero-padded). */
    public int $orderReferencePadLength = Reference::DEFAULT_PAD_LENGTH;
    /** URL prefix for storefront pages: cart, offer, thanks, resend, orders and downloads. */
    public string $storefrontRoutePrefix = StorefrontRoutes::DEFAULT_PREFIX;
    public string $successTemplate = 'handoff/thanks';
    public ?string $privateVolumeUid = null;
    public int $defaultDownloadLimit = 5;
    public int $defaultDownloadExpiryDays = 30;
    public string $partialRefundBehavior = 'keep';
    public bool $resetExpiryOnResend = false;
    public bool $pdfWatermarkEnabled = false;
    public string $pdfWatermarkText = WatermarkText::DEFAULT_TEMPLATE;
    /** header | footer | diagonal */
    public string $pdfWatermarkPosition = WatermarkText::POSITION_FOOTER;
    /** Blank for all pages, or single pages / comma-separated lists / ranges (e.g. "1, 3-5"). */
    public string $pdfWatermarkPages = '';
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
    /**
     * GoHighLevel accounts. Each has its own token, location, tags and optional pipeline.
     * The flat crmGhl* fields below mirror the first account for older project config.
     *
     * @var list<array<string, mixed>>
     */
    public array $crmGhlAccounts = [];
    /** @deprecated Mirrored from crmGhlAccounts[0] */
    public string $crmGhlAccessToken = '$GHL_ACCESS_TOKEN';
    /** @deprecated Mirrored from crmGhlAccounts[0] */
    public string $crmGhlLocationId = '';
    /** @deprecated Mirrored from crmGhlAccounts[0] */
    public string $crmGhlTags = '';
    /** @deprecated Mirrored from crmGhlAccounts[0] */
    public bool $crmGhlCreateOpportunity = false;
    /** @deprecated Mirrored from crmGhlAccounts[0] */
    public string $crmGhlPipelineId = '';
    /** @deprecated Mirrored from crmGhlAccounts[0] */
    public string $crmGhlPipelineStageId = '';

    public bool $crmCollectMarketingConsent = false;
    public bool $crmRequireMarketingConsent = true;
    public string $crmMarketingConsentLabel = 'Email me about related products';

    /** Meta Conversions API. Sent only for buyers whose consent cookie grants the marketing category. */
    public bool $adsMetaEnabled = false;
    public string $adsMetaPixelId = '';
    public string $adsMetaAccessToken = '$META_CAPI_ACCESS_TOKEN';
    /** Meta Events Manager "Test events" code. Leave blank in production. */
    public string $adsMetaTestEventCode = '';

    /** GA4 Measurement Protocol. Google Ads receives the conversion through GA4 key events. */
    public bool $adsGa4Enabled = false;
    public string $adsGa4MeasurementId = '';
    public string $adsGa4ApiSecret = '$GA4_API_SECRET';
    /** 'eu' sends to Google's EU collection endpoint, 'global' to the default one. */
    public string $adsGa4Region = 'eu';

    /** Consent cookie to read. Blank follows Consent by ROOGUL when it is installed, otherwise "consent". */
    public string $adsConsentCookieName = '';
    /** Consent category that must be granted before anything is sent. */
    public string $adsConsentCategory = 'marketing';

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
                'abandonedCheckoutEnabled',
                'resetExpiryOnResend',
                'pdfWatermarkEnabled',
                'crmBrevoEnabled',
                'crmGhlEnabled',
                'crmGhlCreateOpportunity',
                'crmCollectMarketingConsent',
                'crmRequireMarketingConsent',
                'adsMetaEnabled',
                'adsGa4Enabled',
            ], 'boolean'],
            [['crmGhlAccounts'], 'validateGhlAccounts'],
            [['checkoutSessionExpiryMinutes'], 'integer', 'min' => 0, 'max' => 1440],
            [['checkoutSessionExpiryMinutes'], 'validateCheckoutSessionExpiryMinutes'],
            [['defaultDownloadLimit', 'defaultDownloadExpiryDays', 'consentTextVersion'], 'integer', 'min' => 1],
            [['storefrontRoutePrefix'], 'validateStorefrontRoutePrefix'],
            [['pdfWatermarkText'], 'validatePdfWatermarkText'],
            [['pdfWatermarkPosition'], 'in', 'range' => WatermarkText::POSITIONS],
            [['pdfWatermarkPages'], 'validatePdfWatermarkPages'],
            [['orderReferenceFormat'], 'in', 'range' => [Reference::FORMAT_RANDOM, Reference::FORMAT_INCREMENTING]],
            [['orderReferencePrefix'], 'string', 'max' => Reference::MAX_PREFIX_LENGTH],
            [
                ['orderReferencePrefix'],
                'match',
                'pattern' => '/^[A-Za-z0-9_-]*$/',
                'message' => 'Use letters, numbers, hyphens, or underscores (or leave blank).',
            ],
            [['orderReferenceStart'], 'integer', 'min' => 1, 'max' => 999999999],
            [['orderReferencePadLength'], 'integer', 'min' => Reference::MIN_PAD_LENGTH, 'max' => Reference::MAX_PAD_LENGTH],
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
                'abandonedCheckoutGhlTags',
                'adsMetaPixelId',
                'adsMetaAccessToken',
                'adsMetaTestEventCode',
                'adsGa4MeasurementId',
                'adsGa4ApiSecret',
                'adsGa4Region',
                'adsConsentCookieName',
                'adsConsentCategory',
            ], 'string'],
            [['adsMetaPixelId'], 'required', 'when' => fn(self $m) => $m->adsMetaEnabled, 'message' => 'A Meta Pixel ID is required when Meta is enabled.'],
            [['adsMetaPixelId'], 'match', 'pattern' => '/^\d{5,20}$/', 'skipOnEmpty' => true, 'message' => 'The Pixel ID is the numeric ID from Meta Events Manager.'],
            [['adsMetaAccessToken'], 'validateOptionalEnvReference', 'when' => fn(self $m) => $m->adsMetaEnabled],
            [['adsMetaTestEventCode'], 'match', 'pattern' => '/^[A-Za-z0-9_-]{1,32}$/', 'skipOnEmpty' => true, 'message' => 'Use the test code from Events Manager, for example TEST12345.'],
            [['adsGa4MeasurementId'], 'required', 'when' => fn(self $m) => $m->adsGa4Enabled, 'message' => 'A GA4 measurement ID is required when GA4 is enabled.'],
            [['adsGa4MeasurementId'], 'match', 'pattern' => '/^G-[A-Z0-9]{4,20}$/', 'skipOnEmpty' => true, 'message' => 'Use the measurement ID from your GA4 web stream, for example G-ABC123XYZ.'],
            [['adsGa4ApiSecret'], 'validateOptionalEnvReference', 'when' => fn(self $m) => $m->adsGa4Enabled],
            [['adsGa4Region'], 'in', 'range' => ['eu', 'global']],
            [['adsConsentCookieName'], 'match', 'pattern' => '/^[A-Za-z0-9_-]+$/', 'skipOnEmpty' => true, 'message' => 'Cookie names can use letters, numbers, - and _.'],
            [['adsConsentCategory'], 'required'],
            [['adsConsentCategory'], 'match', 'pattern' => '/^[a-z][a-z0-9_-]*$/', 'message' => 'Use the category handle from Consent by ROOGUL, for example marketing.'],
            [['emailFromAddress'], 'email', 'skipOnEmpty' => true],
            [['privateVolumeUid'], 'validatePrivateVolume'],
            [['adminAlertRecipients'], 'validateRecipients'],
            [['crmBrevoApiKey'], 'validateOptionalEnvReference', 'when' => fn(self $m) => $m->crmBrevoEnabled],
            [['crmBrevoListIds'], 'validateBrevoListIds'],
        ];
    }

    public function validateCheckoutSessionExpiryMinutes(string $attribute): void
    {
        $minutes = (int)$this->checkoutSessionExpiryMinutes;
        if ($minutes === 0) {
            return;
        }
        if ($minutes < 30) {
            $this->addError($attribute, Craft::t(
                'handoff-by-roogul',
                'Stripe requires at least 30 minutes. Use 0 for the default (24 hours), or 30–1440.',
            ));
        }
    }

    public function validateGhlAccounts(string $attribute): void
    {
        if (!$this->crmGhlEnabled) {
            return;
        }

        $accounts = $this->ghlAccounts();
        if ($accounts === []) {
            $this->addError($attribute, Craft::t('handoff-by-roogul', 'Add at least one GoHighLevel account with a location ID when GHL is enabled.'));
            return;
        }

        foreach ($accounts as $index => $account) {
            $n = $index + 1;
            if (trim((string)$account['locationId']) === '') {
                $this->addError($attribute, Craft::t('handoff-by-roogul', 'Account {n}: a location ID is required.', ['n' => $n]));
            }
            $tokenRef = trim((string)$account['accessToken']);
            if ($tokenRef === '') {
                $this->addError($attribute, Craft::t('handoff-by-roogul', 'Account {n}: an access token environment variable is required.', ['n' => $n]));
            } elseif ($this->parsedEnv($tokenRef) === null && str_starts_with($tokenRef, '$')) {
                // Env var name is fine to store even if missing locally; only reject non-env plaintext secrets.
            } elseif (!str_starts_with($tokenRef, '$')) {
                $this->addError($attribute, Craft::t('handoff-by-roogul', 'Account {n}: use an environment variable, for example $GHL_ACCESS_TOKEN.', ['n' => $n]));
            }
            if (!empty($account['createOpportunity']) && trim((string)$account['pipelineId']) === '') {
                $this->addError($attribute, Craft::t('handoff-by-roogul', 'Account {n}: a pipeline ID is required when opportunities are enabled.', ['n' => $n]));
            }
        }
    }

    public function validateStorefrontRoutePrefix(string $attribute): void
    {
        $prefix = StorefrontRoutes::normalise((string)$this->$attribute);
        $problem = StorefrontRoutes::problem($prefix);
        if ($problem !== null) {
            $this->addError($attribute, StorefrontRoutes::message($problem, $prefix));
            return;
        }

        // Don't let the storefront shadow an entry section such as /shop/{slug}.
        $uriFormats = [];
        foreach (Craft::$app->getEntries()->getAllSections() as $section) {
            // The URI format is per site, so check every site's setting for this section.
            foreach ($section->getSiteSettings() as $siteSettings) {
                $uriFormats[] = $siteSettings->uriFormat;
            }
        }
        if (StorefrontRoutes::collidesWithUriFormats($prefix, $uriFormats)) {
            $this->addError($attribute, Craft::t('handoff-by-roogul', '“{prefix}” is already used by an entry section. Choose another path.', ['prefix' => $prefix]));
        }
    }

    public function validatePdfWatermarkText(string $attribute): void
    {
        $error = WatermarkText::validate((string)$this->$attribute);
        if ($error !== null) {
            $this->addError($attribute, Craft::t('handoff-by-roogul', $error));
        }
    }

    public function validatePdfWatermarkPages(string $attribute): void
    {
        $error = WatermarkText::validatePages((string)$this->$attribute);
        if ($error !== null) {
            $this->addError($attribute, Craft::t('handoff-by-roogul', $error));
        }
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
        $this->orderReferencePrefix = Reference::normalisePrefix($this->orderReferencePrefix);
        $this->storefrontRoutePrefix = StorefrontRoutes::normalise($this->storefrontRoutePrefix);
        $this->emailFromName = $this->blankToNull($this->emailFromName);
        $this->emailFromAddress = $this->blankToNull($this->emailFromAddress);
        $this->privateVolumeUid = $this->blankToNull($this->privateVolumeUid);
        $this->crmBrevoApiKey = trim($this->crmBrevoApiKey);
        $this->crmBrevoListIds = trim($this->crmBrevoListIds);
        $this->crmGhlAccounts = GhlAccounts::hydrate($this->crmGhlAccounts, [
            'accessToken' => $this->crmGhlAccessToken,
            'locationId' => $this->crmGhlLocationId,
            'tags' => $this->crmGhlTags,
            'createOpportunity' => $this->crmGhlCreateOpportunity,
            'pipelineId' => $this->crmGhlPipelineId,
            'pipelineStageId' => $this->crmGhlPipelineStageId,
        ]);
        $this->mirrorPrimaryGhlAccount();
        $this->crmMarketingConsentLabel = trim($this->crmMarketingConsentLabel);
        if ($this->crmMarketingConsentLabel === '') {
            $this->crmMarketingConsentLabel = 'Email me about related products';
        }
        $this->abandonedCheckoutGhlTags = trim($this->abandonedCheckoutGhlTags);
        $this->checkoutSessionExpiryMinutes = max(0, min(1440, (int)$this->checkoutSessionExpiryMinutes));
        $this->adsMetaPixelId = trim($this->adsMetaPixelId);
        $this->adsMetaAccessToken = trim($this->adsMetaAccessToken);
        $this->adsMetaTestEventCode = trim($this->adsMetaTestEventCode);
        $this->adsGa4MeasurementId = strtoupper(trim($this->adsGa4MeasurementId));
        $this->adsGa4ApiSecret = trim($this->adsGa4ApiSecret);
        $this->adsConsentCookieName = trim($this->adsConsentCookieName);
        $this->adsConsentCategory = strtolower(trim($this->adsConsentCategory));
        if ($this->adsConsentCategory === '') {
            $this->adsConsentCategory = 'marketing';
        }

        return parent::beforeValidate();
    }

    /**
     * Unix timestamp for Checkout Session expires_at, or null to leave Stripe’s default (24 hours).
     * Stripe allows 30 minutes to 24 hours from creation.
     */
    public function checkoutSessionExpiresAt(?int $now = null): ?int
    {
        $minutes = (int)$this->checkoutSessionExpiryMinutes;
        if ($minutes < 30) {
            return null;
        }

        return ($now ?? time()) + (min(1440, $minutes) * 60);
    }

    /** @return list<string> */
    public function abandonedCheckoutGhlTagList(): array
    {
        return GhlAccounts::tagList($this->abandonedCheckoutGhlTags);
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
        $accounts = $this->ghlAccounts();
        $token = $accounts[0]['accessToken'] ?? $this->crmGhlAccessToken;

        return $this->parsedEnv((string)$token);
    }

    /**
     * Effective GHL accounts (stored list, or the legacy single account when the list is empty).
     *
     * @return list<array{
     *   id: string,
     *   label: string,
     *   accessToken: string,
     *   locationId: string,
     *   tags: string,
     *   createOpportunity: bool,
     *   pipelineId: string,
     *   pipelineStageId: string
     * }>
     */
    public function ghlAccounts(): array
    {
        return GhlAccounts::hydrate($this->crmGhlAccounts, [
            'accessToken' => $this->crmGhlAccessToken,
            'locationId' => $this->crmGhlLocationId,
            'tags' => $this->crmGhlTags,
            'createOpportunity' => $this->crmGhlCreateOpportunity,
            'pipelineId' => $this->crmGhlPipelineId,
            'pipelineStageId' => $this->crmGhlPipelineStageId,
        ]);
    }

    /**
     * Accounts for the settings form: existing ones plus one blank row to add another.
     *
     * @return list<array<string, mixed>>
     */
    public function ghlAccountsForForm(): array
    {
        $accounts = $this->ghlAccounts();
        $accounts[] = [
            'id' => '',
            'label' => '',
            'accessToken' => '$GHL_ACCESS_TOKEN',
            'locationId' => '',
            'tags' => '',
            'createOpportunity' => false,
            'pipelineId' => '',
            'pipelineStageId' => '',
        ];

        return $accounts;
    }

    /** Keeps the legacy flat GHL fields in step with the first account. */
    private function mirrorPrimaryGhlAccount(): void
    {
        $primary = $this->crmGhlAccounts[0] ?? null;
        if (!is_array($primary)) {
            $this->crmGhlAccessToken = '$GHL_ACCESS_TOKEN';
            $this->crmGhlLocationId = '';
            $this->crmGhlTags = '';
            $this->crmGhlCreateOpportunity = false;
            $this->crmGhlPipelineId = '';
            $this->crmGhlPipelineStageId = '';

            return;
        }

        $this->crmGhlAccessToken = trim((string)($primary['accessToken'] ?? '$GHL_ACCESS_TOKEN'));
        $this->crmGhlLocationId = trim((string)($primary['locationId'] ?? ''));
        $this->crmGhlTags = trim((string)($primary['tags'] ?? ''));
        $this->crmGhlCreateOpportunity = (bool)($primary['createOpportunity'] ?? false);
        $this->crmGhlPipelineId = trim((string)($primary['pipelineId'] ?? ''));
        $this->crmGhlPipelineStageId = trim((string)($primary['pipelineStageId'] ?? ''));
    }

    public function parsedAdsMetaAccessToken(): ?string
    {
        return $this->parsedEnv($this->adsMetaAccessToken);
    }

    public function parsedAdsGa4ApiSecret(): ?string
    {
        return $this->parsedEnv($this->adsGa4ApiSecret);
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
