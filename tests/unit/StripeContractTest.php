<?php

declare(strict_types=1);

namespace roogul\handoff\tests\unit;

use PHPUnit\Framework\TestCase;
use roogul\handoff\stripe\CheckoutLine;
use roogul\handoff\stripe\CheckoutRequest;
use roogul\handoff\stripe\CheckoutSessionBuilder;
use roogul\handoff\stripe\CheckoutSessionData;
use roogul\handoff\stripe\MappedWebhook;
use roogul\handoff\stripe\ProductPayloads;
use roogul\handoff\stripe\ProductSnapshot;
use roogul\handoff\stripe\WebhookMapper;
use roogul\handoff\stripe\WebhookVerifier;
use Stripe\Event;

final class StripeContractTest extends TestCase
{
    public function testCheckoutSessionCarriesTaxConsentAndMetadata(): void
    {
        $params = (new CheckoutSessionBuilder())->params(new CheckoutRequest(
            lines: [new CheckoutLine('price_123', 9)],
            entryId: 9,
            siteId: 1,
            consentMessage: 'I request immediate access.',
            consentTextVersion: '3',
            successUrl: 'https://example.test/handoff/thanks?session_id={CHECKOUT_SESSION_ID}',
            cancelUrl: 'https://example.test/products/book',
            allowPromotionCodes: true,
        ));

        self::assertSame('payment', $params['mode']);
        self::assertSame([['price' => 'price_123', 'quantity' => 1]], $params['line_items']);
        self::assertTrue($params['automatic_tax']['enabled']);
        self::assertSame('if_required', $params['customer_creation']);
        self::assertTrue($params['allow_promotion_codes']);
        self::assertSame('required', $params['consent_collection']['terms_of_service']);
        self::assertSame('I request immediate access.', $params['custom_text']['terms_of_service_acceptance']['message']);
        self::assertStringContainsString('{CHECKOUT_SESSION_ID}', $params['success_url']);
        self::assertSame('9', $params['metadata']['craftEntryId']);
        self::assertSame('9', $params['metadata']['craftEntryIds']);
        self::assertSame($params['metadata'], $params['payment_intent_data']['metadata']);
    }

    public function testCheckoutSessionSupportsMultipleLines(): void
    {
        $params = (new CheckoutSessionBuilder())->params(new CheckoutRequest(
            lines: [
                new CheckoutLine('price_primary', 10),
                new CheckoutLine('price_offer', 11),
            ],
            entryId: 10,
            siteId: 1,
            consentMessage: 'waiver',
            consentTextVersion: '1',
            successUrl: 'https://example.test/ok?session_id={CHECKOUT_SESSION_ID}',
            cancelUrl: 'https://example.test/cancel',
            allowPromotionCodes: false,
        ));

        self::assertSame([
            ['price' => 'price_primary', 'quantity' => 1],
            ['price' => 'price_offer', 'quantity' => 1],
        ], $params['line_items']);
        self::assertSame('10,11', $params['metadata']['craftEntryIds']);
        self::assertSame('10', $params['metadata']['craftEntryId']);
        self::assertArrayNotHasKey('allow_promotion_codes', $params);
    }

    public function testPromotionCodesStayOffWhenDisabled(): void
    {
        $params = (new CheckoutSessionBuilder())->params(new CheckoutRequest(
            [new CheckoutLine('price_123', 1)],
            1,
            1,
            'waiver',
            '1',
            'https://example.test/ok?session_id={CHECKOUT_SESSION_ID}',
            'https://example.test/cancel',
            false,
        ));
        self::assertArrayNotHasKey('allow_promotion_codes', $params);
    }

    public function testProductPayloads(): void
    {
        $snapshot = $this->snapshot(null, null);
        $create = ProductPayloads::create($snapshot);
        self::assertSame('Guide', $create['name']);
        self::assertSame('txcd_10302000', $create['tax_code']);
        self::assertSame(2500, $create['default_price_data']['unit_amount']);
        self::assertSame('inclusive', $create['default_price_data']['tax_behavior']);
        self::assertSame('https://cdn.example.test/cover.jpg', $create['images'][0]);
        self::assertSame('42', $create['metadata']['craftEntryId']);

        $changed = $this->snapshot('prod_1', 'price_old');
        self::assertFalse(ProductPayloads::needsNewPrice($changed));
        $repriced = new ProductSnapshot(42, 1, 'Guide', 'A short book', null, 2600, 'GBP', 'txcd_10302000', 'inclusive', 'prod_1', 'price_old', 2500, 'GBP', 'inclusive');
        self::assertTrue(ProductPayloads::needsNewPrice($repriced));
        self::assertSame('prod_1', ProductPayloads::newPrice($repriced)['product']);
    }

    public function testOfferPricePayloads(): void
    {
        $snapshot = new ProductSnapshot(
            42,
            1,
            'Guide',
            null,
            null,
            2500,
            'GBP',
            'txcd_10302000',
            'inclusive',
            'prod_1',
            'price_cat',
            2500,
            'GBP',
            'inclusive',
            1500,
            null,
            null,
        );
        self::assertTrue(ProductPayloads::needsNewOfferPrice($snapshot));
        $payload = ProductPayloads::newOfferPrice($snapshot);
        self::assertSame('prod_1', $payload['product']);
        self::assertSame(1500, $payload['unit_amount']);
        self::assertSame('offer', $payload['metadata']['craftPriceRole']);

        $synced = new ProductSnapshot(
            42, 1, 'Guide', null, null, 2500, 'GBP', 'txcd_10302000', 'inclusive',
            'prod_1', 'price_cat', 2500, 'GBP', 'inclusive', 1500, 'price_offer', 1500,
        );
        self::assertFalse(ProductPayloads::needsNewOfferPrice($synced));
    }

    public function testSalePricePayloads(): void
    {
        $snapshot = new ProductSnapshot(
            42, 1, 'Guide', null, null, 2500, 'GBP', 'txcd_10302000', 'inclusive',
            'prod_1', 'price_cat', 2500, 'GBP', 'inclusive', null, null, null, 1800, null, null,
        );
        self::assertTrue(ProductPayloads::needsNewSalePrice($snapshot));
        $payload = ProductPayloads::newSalePrice($snapshot);
        self::assertSame('prod_1', $payload['product']);
        self::assertSame(1800, $payload['unit_amount']);
        self::assertSame('sale', $payload['metadata']['craftPriceRole']);

        $synced = new ProductSnapshot(
            42, 1, 'Guide', null, null, 2500, 'GBP', 'txcd_10302000', 'inclusive',
            'prod_1', 'price_cat', 2500, 'GBP', 'inclusive', null, null, null, 1800, 'price_sale', 1800,
        );
        self::assertFalse(ProductPayloads::needsNewSalePrice($synced));
    }

    public function testSessionReaderCopiesTotalsAndConsent(): void
    {
        $session = \Stripe\Checkout\Session::constructFrom([
            'id' => 'cs_test_1',
            'payment_status' => 'paid',
            'created' => 1_700_000_000,
            'currency' => 'gbp',
            'amount_subtotal' => 1000,
            'amount_total' => 1200,
            'customer' => 'cus_1',
            'payment_intent' => 'pi_1',
            'customer_details' => ['email' => 'buyer@example.com'],
            'total_details' => ['amount_tax' => 200],
            'consent' => ['terms_of_service' => 'accepted'],
            'metadata' => [
                'craftEntryId' => '15',
                'craftSiteId' => '2',
                'consentTextVersion' => '4',
                'craftEntryIds' => '15,16',
            ],
            'line_items' => [
                'data' => [
                    [
                        'description' => 'Guide',
                        'price' => ['id' => 'price_a', 'unit_amount' => 1000],
                    ],
                    [
                        'description' => 'Addon',
                        'price' => ['id' => 'price_b', 'unit_amount' => 500],
                    ],
                ],
            ],
        ]);

        $data = CheckoutSessionData::fromStripeObject($session);
        self::assertSame('paid', $data->paymentStatus);
        self::assertSame('accepted', $data->consent);
        self::assertSame('buyer@example.com', $data->email);
        self::assertSame(200, $data->amountTax);
        self::assertSame(1200, $data->amountTotal);
        self::assertSame('GBP', $data->currency);
        self::assertSame(15, $data->entryId);
        self::assertSame([15, 16], $data->entryIds);
        self::assertCount(2, $data->lines);
        self::assertSame('price_a', $data->lines[0]->priceId);
        self::assertSame(500, $data->lines[1]->amount);
        self::assertSame(2, $data->siteId);
        self::assertSame('4', $data->consentTextVersion);
        self::assertSame('pi_1', $data->paymentIntentId);
    }

    public function testWebhookMapper(): void
    {
        $mapper = new WebhookMapper();
        $fulfil = $mapper->map(Event::constructFrom([
            'id' => 'evt_1',
            'type' => 'checkout.session.completed',
            'data' => ['object' => ['id' => 'cs_1', 'object' => 'checkout.session']],
        ]));
        self::assertSame(MappedWebhook::FULFIL, $fulfil->action);
        self::assertSame('cs_1', $fulfil->sessionId);

        $refund = $mapper->map(Event::constructFrom([
            'id' => 'evt_2',
            'type' => 'charge.refunded',
            'data' => ['object' => [
                'id' => 'ch_1',
                'object' => 'charge',
                'amount' => 1200,
                'amount_refunded' => 400,
                'payment_intent' => 'pi_9',
            ]],
        ]));
        self::assertSame(MappedWebhook::REFUND, $refund->action);
        self::assertSame(400, $refund->amountRefunded);
        self::assertSame('pi_9', $refund->paymentIntentId);

        $failed = $mapper->map(Event::constructFrom([
            'id' => 'evt_3',
            'type' => 'checkout.session.async_payment_failed',
            'data' => ['object' => ['id' => 'cs_2']],
        ]));
        self::assertSame(MappedWebhook::LOG, $failed->action);

        $expired = $mapper->map(Event::constructFrom([
            'id' => 'evt_expired',
            'type' => 'checkout.session.expired',
            'data' => ['object' => ['id' => 'cs_expired']],
        ]));
        self::assertSame(MappedWebhook::ABANDONED, $expired->action);
        self::assertSame('cs_expired', $expired->sessionId);

        $dispute = $mapper->map(Event::constructFrom([
            'id' => 'evt_4',
            'type' => 'charge.dispute.created',
            'data' => ['object' => ['payment_intent' => ['id' => 'pi_3']]],
        ]));
        self::assertSame(MappedWebhook::DISPUTE, $dispute->action);
        self::assertSame('pi_3', $dispute->paymentIntentId);
    }

    public function testCheckoutSessionPrefillsEmailAndExpiry(): void
    {
        $expires = time() + 3600;
        $params = (new CheckoutSessionBuilder())->params(new CheckoutRequest(
            lines: [new CheckoutLine('price_123', 9)],
            entryId: 9,
            siteId: 1,
            consentMessage: 'waiver',
            consentTextVersion: '1',
            successUrl: 'https://example.test/ok?session_id={CHECKOUT_SESSION_ID}',
            cancelUrl: 'https://example.test/cart',
            allowPromotionCodes: true,
            customerEmail: 'buyer@example.com',
            expiresAt: $expires,
        ));

        self::assertSame('buyer@example.com', $params['customer_email']);
        self::assertSame($expires, $params['expires_at']);
    }

    public function testCheckoutSessionDataReadsPrefillEmail(): void
    {
        $data = CheckoutSessionData::fromStripeObject(\Stripe\Checkout\Session::constructFrom([
            'id' => 'cs_prefill',
            'payment_status' => 'unpaid',
            'currency' => 'gbp',
            'amount_subtotal' => 1000,
            'amount_total' => 1000,
            'customer_email' => 'Prefill@Example.com',
            'total_details' => ['amount_tax' => 0],
            'metadata' => [
                'craftEntryId' => '1',
                'craftSiteId' => '1',
                'consentTextVersion' => '1',
                'craftEntryIds' => '1',
            ],
            'line_items' => ['data' => [], 'has_more' => false],
        ]));

        self::assertSame('prefill@example.com', $data->email);
    }

    public function testWebhookVerifierRejectsABadSignature(): void
    {
        $this->expectException(\Stripe\Exception\SignatureVerificationException::class);
        (new WebhookVerifier())->construct('{}', 't=1,v1=deadbeef', 'whsec_test');
    }

    public function testWebhookVerifierAcceptsAMatchingSignature(): void
    {
        $payload = '{"id":"evt_test","object":"event","type":"checkout.session.async_payment_failed","data":{"object":{"id":"cs_test","object":"checkout.session"}}}';
        $secret = 'whsec_test_secret';
        $timestamp = time();
        $signature = hash_hmac('sha256', $timestamp . '.' . $payload, $secret);
        $event = (new WebhookVerifier())->construct($payload, 't=' . $timestamp . ',v1=' . $signature, $secret);
        self::assertSame('evt_test', $event->id);
        self::assertSame('checkout.session.async_payment_failed', $event->type);
    }

    private function snapshot(?string $productId, ?string $priceId): ProductSnapshot
    {
        return new ProductSnapshot(
            42,
            1,
            'Guide',
            'A short book',
            'https://cdn.example.test/cover.jpg',
            2500,
            'GBP',
            'txcd_10302000',
            'inclusive',
            $productId,
            $priceId,
            2500,
            'GBP',
            'inclusive',
        );
    }
}
