<?php

declare(strict_types=1);

namespace roogul\handoff\tests\unit;

use PHPUnit\Framework\TestCase;
use roogul\handoff\models\Settings;
use roogul\handoff\stripe\CheckoutLine;
use roogul\handoff\stripe\CheckoutRequest;
use roogul\handoff\stripe\CheckoutSessionBuilder;
use roogul\handoff\stripe\CheckoutSessionData;

final class CrmSettingsTest extends TestCase
{
    public function testBrevoListAndGhlTagParsing(): void
    {
        $settings = new Settings();
        $settings->crmBrevoListIds = '12, 34, 12, abc';
        $settings->crmGhlTags = 'shop-buyer, digital-download, ';

        self::assertSame([12, 34], $settings->crmBrevoListIdList());
        self::assertSame(['shop-buyer', 'digital-download'], $settings->crmGhlTagList());
    }

    public function testCheckoutKeepsOnlyWaiverOnStripeAndStoresOptInInMetadata(): void
    {
        $params = (new CheckoutSessionBuilder())->params(new CheckoutRequest(
            lines: [new CheckoutLine('price_1', 1)],
            entryId: 1,
            siteId: 1,
            consentMessage: 'waiver',
            consentTextVersion: '1',
            successUrl: 'https://example.test/ok?session_id={CHECKOUT_SESSION_ID}',
            cancelUrl: 'https://example.test/cancel',
            allowPromotionCodes: false,
            marketingOptIn: true,
        ));

        self::assertSame('required', $params['consent_collection']['terms_of_service']);
        self::assertArrayNotHasKey('promotions', $params['consent_collection']);
        self::assertArrayNotHasKey('custom_fields', $params);
        self::assertSame('1', $params['metadata']['marketingOptIn']);
        self::assertSame('1', $params['payment_intent_data']['metadata']['marketingOptIn']);

        $off = (new CheckoutSessionBuilder())->params(new CheckoutRequest(
            lines: [new CheckoutLine('price_1', 1)],
            entryId: 1,
            siteId: 1,
            consentMessage: 'waiver',
            consentTextVersion: '1',
            successUrl: 'https://example.test/ok?session_id={CHECKOUT_SESSION_ID}',
            cancelUrl: 'https://example.test/cancel',
            allowPromotionCodes: false,
            marketingOptIn: false,
        ));
        self::assertSame('0', $off['metadata']['marketingOptIn']);
    }

    public function testSessionReaderParsesMarketingOptInFromMetadata(): void
    {
        $optedIn = CheckoutSessionData::fromStripeObject(\Stripe\Checkout\Session::constructFrom([
            'id' => 'cs_mkt_1',
            'payment_status' => 'paid',
            'currency' => 'gbp',
            'amount_subtotal' => 1000,
            'amount_total' => 1000,
            'customer_details' => ['email' => 'buyer@example.com'],
            'total_details' => ['amount_tax' => 0],
            'consent' => ['terms_of_service' => 'accepted'],
            'metadata' => [
                'craftEntryId' => '1',
                'craftSiteId' => '1',
                'consentTextVersion' => '1',
                'marketingOptIn' => '1',
            ],
            'line_items' => ['data' => []],
        ]));
        self::assertTrue($optedIn->marketingOptIn);

        $optedOut = CheckoutSessionData::fromStripeObject(\Stripe\Checkout\Session::constructFrom([
            'id' => 'cs_mkt_2',
            'payment_status' => 'paid',
            'currency' => 'gbp',
            'amount_subtotal' => 1000,
            'amount_total' => 1000,
            'customer_details' => ['email' => 'buyer@example.com'],
            'total_details' => ['amount_tax' => 0],
            'consent' => ['terms_of_service' => 'accepted'],
            'metadata' => [
                'craftEntryId' => '1',
                'craftSiteId' => '1',
                'consentTextVersion' => '1',
                'marketingOptIn' => '0',
            ],
            'line_items' => ['data' => []],
        ]));
        self::assertFalse($optedOut->marketingOptIn);
    }

    public function testBlankToNullHelper(): void
    {
        $settings = new Settings();
        self::assertSame('pipe_1', $settings->blankToNull('pipe_1'));
        self::assertNull($settings->blankToNull(''));
    }
}
