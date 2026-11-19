<?php

declare(strict_types=1);

namespace roogul\handoff\services;

use Craft;
use craft\base\Component;
use craft\elements\Entry;
use craft\helpers\UrlHelper;
use roogul\handoff\errors\NotPurchasableException;
use roogul\handoff\Plugin;
use roogul\handoff\records\ConsentVersionRecord;
use roogul\handoff\stripe\CheckoutLine;
use roogul\handoff\stripe\CheckoutRequest;
use roogul\handoff\stripe\CheckoutSessionBuilder;
use roogul\handoff\stripe\StripeClientFactory;
use Stripe\Exception\ApiErrorException;

class Checkout extends Component
{
    /**
     * Starts the offer step when the primary has valid upsells; otherwise creates Checkout immediately.
     *
     * @return array{type: 'offer'|'checkout', url: string}
     */
    public function start(int $entryId, bool $marketingOptIn = false): array
    {
        $entry = $this->requirePurchasableEntry($entryId);
        if (Plugin::getInstance()->products->hasValidUpsells($entry)) {
            $params = ['entryId' => $entry->id];
            if ($marketingOptIn) {
                $params['marketingOptIn'] = '1';
            }

            return [
                'type' => 'offer',
                'url' => UrlHelper::siteUrl('handoff/offer', $params),
            ];
        }

        return [
            'type' => 'checkout',
            'url' => $this->createSession((int)$entry->id, [], $marketingOptIn),
        ];
    }

    /**
     * @param list<int> $upsellEntryIds
     */
    public function createSession(int $entryId, array $upsellEntryIds = [], bool $marketingOptIn = false): string
    {
        $entry = $this->requirePurchasableEntry($entryId);
        $product = Plugin::getInstance()->products->value($entry);
        $settings = Plugin::getInstance()->getSettings();
        $secret = $settings->parsedSecretKey();
        if ($product === null || !$product->stripePriceId || $secret === null) {
            throw new NotPurchasableException(
                Craft::t('handoff-by-roogul', 'This product isn’t ready for sale yet.'),
                $entry->getUrl() ?: Craft::$app->getSites()->getCurrentSite()->getBaseUrl(),
            );
        }

        $primaryPriceId = $product->effectiveStripePriceId();
        if ($primaryPriceId === null || $primaryPriceId === '') {
            throw new NotPurchasableException(
                Craft::t('handoff-by-roogul', 'This product isn’t ready for sale yet.'),
                $entry->getUrl() ?: Craft::$app->getSites()->getCurrentSite()->getBaseUrl(),
            );
        }
        $lines = [new CheckoutLine($primaryPriceId, (int)$entry->id)];
        foreach (Plugin::getInstance()->products->resolveSelectedUpsells($entry, $upsellEntryIds) as $upsell) {
            $upsellProduct = Plugin::getInstance()->products->value($upsell);
            if ($upsellProduct === null || !$upsellProduct->stripeOfferPriceId) {
                continue;
            }
            $lines[] = new CheckoutLine($upsellProduct->stripeOfferPriceId, (int)$upsell->id);
        }

        $version = ConsentVersionRecord::find()->orderBy(['version' => SORT_DESC])->one();
        $consentVersion = $version ? (string)$version->version : (string)$settings->consentTextVersion;
        $consentText = $version ? (string)$version->text : $settings->consentText;

        $success = UrlHelper::siteUrl('handoff/thanks');
        $success .= (str_contains($success, '?') ? '&' : '?') . 'session_id={CHECKOUT_SESSION_ID}';

        // Only honour opt-in when the client chose to collect it (unticked = false).
        $optIn = $settings->crmCollectMarketingConsent && $marketingOptIn;

        $request = new CheckoutRequest(
            lines: $lines,
            entryId: (int)$entry->id,
            siteId: (int)$entry->siteId,
            consentMessage: $consentText,
            consentTextVersion: $consentVersion,
            successUrl: $success,
            cancelUrl: $entry->getUrl() ?: Craft::$app->getSites()->getCurrentSite()->getBaseUrl(),
            allowPromotionCodes: (bool)$settings->allowPromotionCodes,
            marketingOptIn: $optIn,
        );

        $params = (new CheckoutSessionBuilder())->params($request);
        try {
            $session = (new StripeClientFactory())->make($secret)->checkout->sessions->create($params);
        } catch (ApiErrorException $e) {
            Craft::error($e->getMessage(), __METHOD__);
            throw new NotPurchasableException(
                Craft::t('handoff-by-roogul', 'Checkout could not be started. Please try again.'),
                $entry->getUrl() ?: Craft::$app->getSites()->getCurrentSite()->getBaseUrl(),
            );
        }
        if (!isset($session->url) || !is_string($session->url) || $session->url === '') {
            throw new NotPurchasableException(
                Craft::t('handoff-by-roogul', 'Checkout could not be started. Please try again.'),
                $entry->getUrl() ?: Craft::$app->getSites()->getCurrentSite()->getBaseUrl(),
            );
        }

        return $session->url;
    }

    private function requirePurchasableEntry(int $entryId): Entry
    {
        $site = Craft::$app->getSites()->getCurrentSite();
        $entry = Entry::find()
            ->id($entryId)
            ->siteId($site->id)
            ->status(Entry::STATUS_LIVE)
            ->drafts(false)
            ->provisionalDrafts(false)
            ->revisions(false)
            ->one();

        $back = $entry?->getUrl() ?: $site->getBaseUrl();
        if (!$entry) {
            throw new NotPurchasableException(
                Craft::t('handoff-by-roogul', 'This product isn’t available.'),
                $back,
            );
        }
        if (!Plugin::getInstance()->products->isPurchasable($entry)) {
            throw new NotPurchasableException(
                Craft::t('handoff-by-roogul', 'This product isn’t available.'),
                $entry->getUrl() ?: $back,
            );
        }

        return $entry;
    }
}
