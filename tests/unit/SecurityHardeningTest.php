<?php

declare(strict_types=1);

namespace roogul\handoff\tests\unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use roogul\handoff\domain\DbRetry;
use roogul\handoff\domain\Money;
use roogul\handoff\domain\OrderEffects;
use roogul\handoff\domain\RateLimit;
use roogul\handoff\domain\ThanksAccess;
use roogul\handoff\domain\ThanksGate;
use roogul\handoff\elements\db\OrderQuery;
use roogul\handoff\elements\exporters\OrderExporter;
use roogul\handoff\elements\Order;
use roogul\handoff\jobs\SendOrderEmailJob;
use roogul\handoff\models\DigitalProduct;
use roogul\handoff\stripe\CheckoutSessionData;
use roogul\handoff\services\Products;
use roogul\handoff\stripe\PartialSyncException;
use roogul\handoff\stripe\ProductSnapshot;
use roogul\handoff\stripe\ProductSyncer;
use roogul\handoff\stripe\StripeClientFactory;

/**
 * Regression tests for the December 2026 security and throughput audit.
 */
final class SecurityHardeningTest extends TestCase
{
    /** @return array<string, array{mixed}> */
    public static function hostileLookupValues(): array
    {
        return [
            'falsy zero' => ['0'],
            'wildcard' => ['*'],
            'prefix wildcard' => ['cs_live_*'],
            'not empty keyword' => [':notempty:'],
            'negation' => ['!=x'],
            'not keyword' => ['not x'],
            'comma list' => ['a,b'],
            'and list' => ['and, a, b'],
            'email wildcard' => ['*@gmail.com'],
        ];
    }

    #[DataProvider('hostileLookupValues')]
    public function testOrderLookupsMatchQuerySyntaxLiterally(string $value): void
    {
        // Craft's parseParam syntax must never apply: the value is compared as-is.
        self::assertSame(['shop_orders.stripeCheckoutSessionId' => $value], OrderQuery::exactCondition('shop_orders.stripeCheckoutSessionId', $value));
    }

    public function testOrderLookupsWithEmptyValuesMatchNothing(): void
    {
        self::assertNull(OrderQuery::exactCondition('c', null));
        self::assertSame('0=1', OrderQuery::exactCondition('c', ''));
        self::assertSame('0=1', OrderQuery::exactCondition('c', []));
        self::assertSame('0=1', OrderQuery::exactCondition('c', [null, '', false]));
        self::assertSame('0=1', OrderQuery::exactCondition('c', 1.5));
        self::assertSame(['c' => ['a', 'b']], OrderQuery::exactCondition('c', ['a', 'b', 'a']));
        self::assertSame(['c' => '7'], OrderQuery::exactCondition('c', 7));
    }

    public function testThanksSessionIdFormat(): void
    {
        self::assertTrue(ThanksAccess::isCheckoutSessionId('cs_test_a1B2c3'));
        self::assertTrue(ThanksAccess::isCheckoutSessionId('cs_live_a1B2c3D4e5'));
        foreach (['', '0', '*', ':notempty:', 'cs_test_*', 'cs_live_', 'cs_other_abc', 'pi_123', "cs_test_a\n", 'cs_test_a,b', 'cs_test_' . str_repeat('a', 241)] as $bad) {
            self::assertFalse(ThanksAccess::isCheckoutSessionId($bad), $bad);
        }
    }

    public function testThanksAccessNeedsTheBuyingBrowserOrAFreshOrder(): void
    {
        $now = 1_800_000_000;
        // The browser that started checkout, within a day.
        self::assertTrue(ThanksAccess::allows($now - 60, $now - 7200, $now));
        self::assertTrue(ThanksAccess::allows($now - ThanksAccess::BROWSER_SECONDS, null, $now));
        self::assertFalse(ThanksAccess::allows($now - ThanksAccess::BROWSER_SECONDS - 1, $now - 7200, $now));
        // Any browser while the order is fresh.
        self::assertTrue(ThanksAccess::allows(null, $now - 300, $now));
        self::assertTrue(ThanksAccess::allows(null, $now - ThanksAccess::FRESH_ORDER_SECONDS, $now));
        // A leaked session ID for an older order gets nothing.
        self::assertFalse(ThanksAccess::allows(null, $now - ThanksAccess::FRESH_ORDER_SECONDS - 1, $now));
        self::assertFalse(ThanksAccess::allows(null, null, $now));
    }

    public function testThanksClaimsArePrunedAndBounded(): void
    {
        $now = 1_800_000_000;
        $claims = ['cs_test_old' => $now - ThanksAccess::BROWSER_SECONDS - 10, 'junk' => 'x', 5 => $now];
        $claims = ThanksAccess::remember($claims, 'cs_test_new', $now);
        self::assertSame(['cs_test_new' => $now], $claims);

        for ($i = 0; $i < ThanksAccess::MAX_REMEMBERED + 5; $i++) {
            $claims = ThanksAccess::remember($claims, 'cs_test_' . $i, $now);
        }
        self::assertCount(ThanksAccess::MAX_REMEMBERED, $claims);
        self::assertArrayHasKey('cs_test_' . (ThanksAccess::MAX_REMEMBERED + 4), $claims);
    }

    public function testThanksViewStates(): void
    {
        $now = 1_800_000_000;
        // No order yet: keep polling.
        self::assertSame(['state' => 'pending', 'gateTtl' => 0], ThanksAccess::view(false, null, null, false, null, $now));
        // Old order, no claim: the session ID alone is not enough.
        self::assertSame(['state' => 'missing', 'gateTtl' => 0], ThanksAccess::view(true, null, $now - 7200, false, null, $now));
        // Held for review: no links.
        self::assertSame(['state' => 'review', 'gateTtl' => 0], ThanksAccess::view(true, null, $now - 60, true, 'dispute', $now));
        self::assertSame('review', ThanksAccess::view(true, null, $now - 60, true, 'files_missing', $now)['state']);
        // Delivered despite unmatched Stripe lines: the links were emailed, so show them here too.
        self::assertSame('ready', ThanksAccess::view(true, null, $now - 60, true, 'line_mismatch', $now)['state']);
        self::assertSame('ready', ThanksAccess::view(true, $now - 60, $now - 7200, false, null, $now)['state']);
    }

    public function testThanksGateNeverOutlivesAccess(): void
    {
        $now = 1_800_000_000;
        // Fresh order, no claim: the gate ends with the fresh window (plus the minimum).
        self::assertSame(ThanksAccess::FRESH_ORDER_SECONDS - 600, ThanksAccess::gateTtl(null, $now - 600, $now));
        self::assertSame(ThanksAccess::MIN_GATE_SECONDS, ThanksAccess::gateTtl(null, $now - ThanksAccess::FRESH_ORDER_SECONDS + 1, $now));
        // Claimed browser: capped at the gate's own TTL.
        self::assertSame(ThanksGate::TTL_SECONDS, ThanksAccess::gateTtl($now - 60, $now - 7200, $now));
        self::assertSame(ThanksAccess::MIN_GATE_SECONDS, ThanksAccess::gateTtl($now - ThanksAccess::BROWSER_SECONDS, null, $now));
        self::assertSame(ThanksAccess::FRESH_ORDER_SECONDS - 600, ThanksAccess::view(true, null, $now - 600, false, null, $now)['gateTtl']);
    }

    public function testThanksClaimsFromCookieAreValidated(): void
    {
        $now = 1_800_000_000;
        $stored = [
            'cs_test_ok' => $now - 60,
            'cs_test_old' => $now - ThanksAccess::BROWSER_SECONDS - 1,
            'cs_test_future' => $now + 60,
            'cs_test_string' => (string)($now - 60),
            'not_a_session' => $now - 60,
            7 => $now,
        ];
        self::assertSame(['cs_test_ok' => $now - 60], ThanksAccess::claims($stored, $now));
        self::assertSame([], ThanksAccess::claims('junk', $now));
        self::assertSame([], ThanksAccess::claims(null, $now));
    }

    public function testReferenceCollisionIsToldApartFromDuplicateSession(): void
    {
        $sessionId = 'cs_live_a1YS1URlnyQCN5fUUduORoQ7Pw41PJqDWkIVQCpJPqkfIhd6tc9ADbfFzz';
        self::assertSame(66, strlen($sessionId));
        // MySQL prints at most 64 characters of the duplicate value.
        $mysqlSession = ['23000', 1062, "Duplicate entry '" . substr($sessionId, 0, 64) . "' for key 'shop_orders.idx_x'"];
        self::assertFalse(DbRetry::isDuplicateOf($mysqlSession, 'RGL-ABC123'));
        self::assertFalse(DbRetry::isDuplicateOf($mysqlSession, 'a1YS'), 'a short value inside the session ID is not a match');
        self::assertTrue(DbRetry::isDuplicateOf($mysqlSession, $sessionId), 'truncated value still matches its own prefix');

        $mysqlReference = ['23000', 1062, "Duplicate entry 'RGL-1001' for key 'shop_orders.idx_y'"];
        self::assertTrue(DbRetry::isDuplicateOf($mysqlReference, 'RGL-1001'));
        self::assertFalse(DbRetry::isDuplicateOf($mysqlReference, 'RGL-100'));

        $pgReference = ['23505', 7, "ERROR:  duplicate key value violates unique constraint \"idx_y\"\nDETAIL:  Key (reference)=(RGL-1001) already exists."];
        self::assertTrue(DbRetry::isDuplicateOf($pgReference, 'RGL-1001'));
        self::assertFalse(DbRetry::isDuplicateOf($pgReference, 'RGL-100'));

        self::assertFalse(DbRetry::isDuplicateOf(null, 'RGL-1001'));
        self::assertFalse(DbRetry::isDuplicateOf(['23000', 1062, ''], 'RGL-1001'));
    }

    public function testOrderTypeIsRecognisedInRequestParams(): void
    {
        self::assertTrue(Order::isRequestedType(Order::class));
        self::assertTrue(Order::isRequestedType('\\' . strtoupper(Order::class)));
        self::assertTrue(Order::isRequestedType(' ' . Order::class . ' '));
        self::assertTrue(Order::isRequestedType(null, [['type' => 'craft\\elements\\Entry'], ['type' => Order::class]]));
        self::assertFalse(Order::isRequestedType('craft\\elements\\Entry', [['type' => 'craft\\elements\\Asset'], 'junk', ['id' => 1]]));
        self::assertFalse(Order::isRequestedType(['x' => Order::class]));
        self::assertFalse(Order::isRequestedType(null));
    }

    public function testOrderExportLeavesOutCredentials(): void
    {
        $order = (new \ReflectionClass(Order::class))->newInstanceWithoutConstructor();
        $order->reference = 'RGL-1';
        $order->accessTokenHash = 'hash';
        $order->accessTokenCipher = 'cipher';
        $order->stripeCheckoutSessionId = 'cs_test_secret';
        $row = OrderExporter::row($order, ['Ebook', 'Course']);
        self::assertSame('Ebook, Course', $row['products']);
        foreach (['accessTokenHash', 'accessTokenCipher', 'stripeCheckoutSessionId'] as $column) {
            self::assertArrayNotHasKey($column, $row);
        }
        self::assertNotContains('cs_test_secret', $row);
        self::assertNotContains('hash', $row);
        self::assertNotContains('cipher', $row);
    }

    public function testOrdersCannotBeReferenced(): void
    {
        self::assertNull(Order::refHandle());
    }

    public function testDeliveryRetriesKeepIssuedLinksAndStayWithinQueueLimits(): void
    {
        // A CP resend whose rotation failed must rotate on retry; once links went out, reuse them.
        self::assertTrue(SendOrderEmailJob::retryRotates(true, false));
        self::assertFalse(SendOrderEmailJob::retryRotates(true, true));
        self::assertFalse(SendOrderEmailJob::retryRotates(false, false));
        self::assertSame(60, SendOrderEmailJob::retryDelay(1));
        self::assertSame(300, SendOrderEmailJob::retryDelay(2));
        self::assertSame(900, SendOrderEmailJob::retryDelay(3));
        self::assertSame(900, SendOrderEmailJob::retryDelay(9));
        foreach (SendOrderEmailJob::BACKOFF as $delay) {
            self::assertLessThanOrEqual(900, $delay, 'SQS rejects delays over 900 s');
        }
        self::assertCount(SendOrderEmailJob::MAX_ATTEMPTS - 1, SendOrderEmailJob::BACKOFF);
    }

    public function testStripeCreatesCarryAnIdempotencyKey(): void
    {
        $capture = new class implements \Stripe\HttpClient\ClientInterface {
            /** @var list<array{method: string, headers: list<string>}> */
            public array $requests = [];

            public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null)
            {
                $this->requests[] = ['method' => $method, 'headers' => $headers];

                return ['{"id":"coupon_x","object":"coupon"}', 200, []];
            }
        };
        \Stripe\ApiRequestor::setHttpClient($capture);
        try {
            $client = (new StripeClientFactory())->make('sk_test_unit');
            $client->coupons->create(['percent_off' => 10, 'duration' => 'once'], StripeClientFactory::idempotent());
            $client->coupons->create(['percent_off' => 10, 'duration' => 'once'], StripeClientFactory::idempotent());
        } finally {
            \Stripe\ApiRequestor::setHttpClient(null);
        }

        $keys = [];
        foreach ($capture->requests as $request) {
            foreach ($request['headers'] as $header) {
                if (stripos($header, 'Idempotency-Key: ') === 0) {
                    $keys[] = substr($header, strlen('Idempotency-Key: '));
                }
            }
        }
        self::assertCount(2, $keys);
        self::assertNotSame($keys[0], $keys[1], 'each logical create gets its own key');
        self::assertStringStartsWith('handoff-', $keys[0]);
    }

    public function testSalePricesMustBeSyncedWhileTheSaleIsLive(): void
    {
        $product = DigitalProduct::blank('GBP');
        $product->price = 1500;
        $product->syncedPrice = 1500;
        $product->saleEnabled = true;
        $product->salePrice = 1000;
        $product->syncedSalePrice = 1200; // sale price edited, sync not run yet
        self::assertFalse($product->syncedPricesMatch('GBP', null));
        $product->syncedSalePrice = 1000;
        self::assertTrue($product->syncedPricesMatch('GBP', null));

        // A sale that hasn't started yet doesn't block the catalogue price.
        $product->syncedSalePrice = 1200;
        $product->saleStartsAt = new \DateTimeImmutable('+2 days');
        self::assertTrue($product->syncedPricesMatch('GBP', null));
    }

    public function testTaxBehaviourIsOnlyComparedWhenAsked(): void
    {
        $product = DigitalProduct::blank('GBP');
        $product->price = 1500;
        $product->syncedPrice = 1500;
        $product->syncedTaxBehavior = 'inclusive';
        // Purchasability passes null: a tax setting change must not take the catalogue offline.
        self::assertTrue($product->syncedPricesMatch('GBP', null));
        self::assertFalse($product->syncedPricesMatch('GBP', 'exclusive'));
    }

    public function testRateLimitUsesFixedWindows(): void
    {
        $a = RateLimit::windowKey('checkout:x', 600, 1_800_000_000);
        $b = RateLimit::windowKey('checkout:x', 600, 1_800_000_000 + 599 - (1_800_000_000 % 600));
        $c = RateLimit::windowKey('checkout:x', 600, 1_800_000_000 + 600 - (1_800_000_000 % 600));
        self::assertSame($a, $b, 'same window');
        self::assertNotSame($a, $c, 'next window starts a fresh count');
        self::assertNotSame($a, RateLimit::windowKey('checkout:x', 60, 1_800_000_000), 'window size is part of the key');

        // The TTL never outlives the window, however late in the window the hit lands.
        $start = 1_800_000_000 - (1_800_000_000 % 600);
        self::assertSame(605, RateLimit::ttl(600, $start));
        self::assertSame(6, RateLimit::ttl(600, $start + 599));
    }

    public function testDbRetryRecognisesDeadlocksOnly(): void
    {
        self::assertTrue(DbRetry::isTransient(['40001', 1213, 'Deadlock found when trying to get lock']));
        self::assertTrue(DbRetry::isTransient(['HY000', 1205, 'Lock wait timeout exceeded']));
        self::assertTrue(DbRetry::isTransient(['40P01', 7, 'deadlock detected']));
        self::assertFalse(DbRetry::isTransient(['23000', 1062, 'Duplicate entry']));
        self::assertFalse(DbRetry::isTransient(['42S02', 1146, 'Table does not exist']));
        self::assertFalse(DbRetry::isTransient(null));
        self::assertFalse(DbRetry::isTransient([]));
    }

    public function testZeroTotalCheckoutsAreSettled(): void
    {
        self::assertTrue(self::session('paid', 1200)->isSettled());
        self::assertTrue(self::session('no_payment_required', 0)->isSettled());
        self::assertFalse(self::session('no_payment_required', 500)->isSettled());
        self::assertFalse(self::session('unpaid', 1200)->isSettled());
    }

    public function testLineItemsBeyondTheFirstPageAreReadOrFlagged(): void
    {
        $base = [
            'id' => 'cs_test_big',
            'payment_status' => 'paid',
            'amount_total' => 1100,
            'metadata' => ['craftEntryIds' => implode(',', range(1, 11))],
        ];
        $firstPage = array_map(static fn(int $i) => ['price' => ['id' => 'price_' . $i, 'unit_amount' => 100]], range(1, 10));

        $truncated = CheckoutSessionData::fromStripeObject(\Stripe\Checkout\Session::constructFrom($base + [
            'line_items' => ['data' => $firstPage, 'has_more' => true],
        ]));
        self::assertFalse($truncated->linesComplete);
        self::assertCount(10, $truncated->lines);

        $all = array_map(
            static fn(int $i) => \Stripe\LineItem::constructFrom(['price' => ['id' => 'price_' . $i, 'unit_amount' => 100]]),
            range(1, 11),
        );
        $full = CheckoutSessionData::fromStripeObject(\Stripe\Checkout\Session::constructFrom($base + [
            'line_items' => ['data' => $firstPage, 'has_more' => true],
        ]), $all);
        self::assertTrue($full->linesComplete);
        self::assertCount(11, $full->lines);
        self::assertSame('price_11', $full->lines[10]->priceId);

        $small = CheckoutSessionData::fromStripeObject(\Stripe\Checkout\Session::constructFrom($base + [
            'line_items' => ['data' => array_slice($firstPage, 0, 2), 'has_more' => false],
        ]));
        self::assertTrue($small->linesComplete);
    }

    public function testStalePricesAreNotSold(): void
    {
        $product = DigitalProduct::blank('GBP');
        $product->price = 1500;
        $product->syncedPrice = 1500;
        $product->syncedCurrency = 'GBP';
        $product->syncedTaxBehavior = 'inclusive';
        self::assertTrue($product->syncedPricesMatch('GBP', 'inclusive'));

        $product->price = 900; // edited, sync job not run yet
        self::assertFalse($product->syncedPricesMatch('GBP', 'inclusive'));
        $product->price = 1500;
        self::assertFalse($product->syncedPricesMatch('USD', 'inclusive'));
        self::assertFalse($product->syncedPricesMatch('GBP', 'exclusive'));

        // Older snapshots without currency or tax data are not treated as a mismatch.
        $product->syncedCurrency = null;
        $product->syncedTaxBehavior = null;
        self::assertTrue($product->syncedPricesMatch('GBP', 'exclusive'));

        $product->offerPrice = 700;
        $product->syncedOfferPrice = 900;
        self::assertFalse($product->syncedOfferPriceMatches());
        $product->syncedOfferPrice = 700;
        self::assertTrue($product->syncedOfferPriceMatches());
    }

    public function testStripeAmountCeilingFitsIntColumns(): void
    {
        // Prices and fixed discounts are validated against maxAmount(); the columns are signed INT.
        // Stripe's 8-digit limit applies only to some payment methods, so it isn't enforced here.
        self::assertSame(Money::MAX_STORED_AMOUNT, Money::maxAmount('GBP'));
        self::assertSame(Money::MAX_STORED_AMOUNT, Money::maxAmount('jpy'));
        self::assertSame(Money::MAX_STORED_AMOUNT, Money::maxAmount('INR'));
        // Stripe allows more digits in IDR and COP, but the INT columns cap them.
        self::assertSame(Money::MAX_STORED_AMOUNT, Money::maxAmount('idr'));
        self::assertSame(Money::MAX_STORED_AMOUNT, Money::maxAmount('COP'));
        self::assertSame(2_147_483_647, Money::MAX_STORED_AMOUNT);
        // An IDR course at Rp 1,500,000 (150,000,000 minor units) stays valid.
        self::assertGreaterThan(150_000_000, Money::maxAmount('IDR'));
    }

    public function testOrderEffectsListWhatANewOrderOwes(): void
    {
        self::assertSame(['email', 'crm_event', 'crm', 'ads'], OrderEffects::owed(true, null));
        self::assertSame(['email', 'alert:line_mismatch:3:2', 'crm_event', 'crm', 'ads'], OrderEffects::owed(true, 'line_mismatch', 3, 2));
        self::assertSame(['alert:consent_missing', 'crm_event', 'crm', 'ads'], OrderEffects::owed(false, 'consent_missing'));
        self::assertSame(['alert:bad_reason_', 'crm_event', 'crm', 'ads'], OrderEffects::owed(false, 'Bad reason!'));

        self::assertSame(['reason' => 'line_mismatch', 'purchased' => 3, 'matched' => 2], OrderEffects::alert('alert:line_mismatch:3:2'));
        self::assertSame(['reason' => 'files_missing', 'purchased' => 0, 'matched' => 0], OrderEffects::alert('alert:files_missing'));
        self::assertNull(OrderEffects::alert('email'));
        self::assertNull(OrderEffects::alert('alert:'));
    }

    public function testReplayedEffectsThatNoLongerApplyAreDropped(): void
    {
        // A fresh order: everything runs.
        foreach (['email', 'crm_event', 'crm', 'ads', 'alert:files_missing'] as $effect) {
            self::assertFalse(OrderEffects::obsolete($effect, false, false), $effect);
        }
        // Links already issued (a resend ran first): a second delivery email would only rotate them.
        self::assertTrue(OrderEffects::obsolete('email', true, false));
        self::assertFalse(OrderEffects::obsolete('crm', true, false));
        // Refunded in full or disputed: no email, CRM or conversions, but admins still hear about it.
        foreach (['email', 'crm_event', 'crm', 'ads'] as $effect) {
            self::assertTrue(OrderEffects::obsolete($effect, false, true), $effect);
        }
        self::assertFalse(OrderEffects::obsolete('alert:line_mismatch:2:1', true, true));
        // Every download revoked (partial refund under "revoke"): no email with dead links, but
        // the sale partly stands, so CRM and conversions still run.
        self::assertTrue(OrderEffects::obsolete('email', false, false, true));
        self::assertFalse(OrderEffects::obsolete('crm', false, false, true));
        self::assertFalse(OrderEffects::obsolete('ads', false, false, true));
    }

    public function testOrderEffectsRoundTripAndClearWhenDone(): void
    {
        $owed = OrderEffects::owed(true, 'line_mismatch', 2, 1);
        $stored = OrderEffects::encode($owed);
        self::assertIsString($stored);
        self::assertLessThanOrEqual(255, strlen($stored), 'fits the varchar(255) column');
        self::assertSame($owed, OrderEffects::decode($stored));

        $left = OrderEffects::without($owed, 'email');
        self::assertSame(['alert:line_mismatch:2:1', 'crm_event', 'crm', 'ads'], $left);
        foreach ($left as $effect) {
            $left = OrderEffects::without($left, $effect);
        }
        self::assertNull(OrderEffects::encode($left), 'nothing owed is stored as NULL');

        // Junk in the column is ignored rather than run.
        self::assertSame([], OrderEffects::decode(null));
        self::assertSame([], OrderEffects::decode('not json'));
        self::assertSame(['crm'], OrderEffects::decode('["crm","rm -rf",7,"crm",{"a":1}]'));

        // The longest possible list still fits the column.
        $longest = OrderEffects::encode(OrderEffects::owed(true, str_repeat('x', 200)));
        self::assertLessThanOrEqual(255, strlen((string)$longest));
        $mismatch = OrderEffects::encode(OrderEffects::owed(true, 'line_mismatch', 999_999, 999_999));
        self::assertLessThanOrEqual(255, strlen((string)$mismatch));
    }

    public function testPendingPriceSyncHasATimeLimit(): void
    {
        $now = 1_800_000_000;
        $justSaved = new \DateTimeImmutable('@' . ($now - 60));
        $longAgo = new \DateTimeImmutable('@' . ($now - Products::PRICE_SYNC_GRACE_SECONDS - 1));
        self::assertFalse(Products::syncIsOverdue($justSaved, $now));
        self::assertTrue(Products::syncIsOverdue($longAgo, $now));
        self::assertTrue(Products::syncIsOverdue(null, $now));
    }

    public function testRateLimitedPagesAreToldWhenTheWindowEnds(): void
    {
        $start = 1_800_000_000 - (1_800_000_000 % 60);
        self::assertSame(60, RateLimit::secondsUntilReset(60, $start));
        self::assertSame(1, RateLimit::secondsUntilReset(60, $start + 59));
        self::assertSame(30, RateLimit::secondsUntilReset(60, $start + 30));
    }

    public function testNewProductKeepsItsStripeIdsWhenALaterPriceFails(): void
    {
        $fake = self::fakeStripe(['fail' => ['create:offer']]);
        \Stripe\ApiRequestor::setHttpClient($fake);
        try {
            $syncer = new ProductSyncer((new StripeClientFactory())->make('sk_test_unit'));
            $syncer->sync(new ProductSnapshot(
                entryId: 1, siteId: 1, name: 'Book', description: null, imageUrl: null,
                price: 1500, currency: 'GBP', taxCode: 'txcd_10302000', taxBehavior: 'exclusive',
                stripeProductId: null, stripePriceId: null, syncedPrice: null, syncedCurrency: null, syncedTaxBehavior: null,
                offerPrice: 900,
            ));
            self::fail('The offer Price failure should surface.');
        } catch (PartialSyncException $e) {
            self::assertSame('prod_new', $e->productId);
            self::assertSame('price_default', $e->priceId);
            self::assertSame(1500, $e->price);
            self::assertInstanceOf(\Stripe\Exception\ApiErrorException::class, $e->getPrevious());
        } finally {
            \Stripe\ApiRequestor::setHttpClient(null);
        }
        self::assertSame(1, $fake->productCreates, 'one Product, never a second');
    }

    public function testPriceChangeKeepsTheNewPriceWhenALaterPriceFails(): void
    {
        $fake = self::fakeStripe(['fail' => ['create:offer']]);
        \Stripe\ApiRequestor::setHttpClient($fake);
        try {
            $syncer = new ProductSyncer((new StripeClientFactory())->make('sk_test_unit'));
            $syncer->sync(new ProductSnapshot(
                entryId: 1, siteId: 1, name: 'Book', description: null, imageUrl: null,
                price: 1500, currency: 'GBP', taxCode: 'txcd_10302000', taxBehavior: 'exclusive',
                stripeProductId: 'prod_1', stripePriceId: 'price_old', syncedPrice: 1000, syncedCurrency: 'GBP', syncedTaxBehavior: 'exclusive',
                offerPrice: 900,
            ));
            self::fail('The offer Price failure should surface.');
        } catch (PartialSyncException $e) {
            self::assertSame('prod_1', $e->productId);
            self::assertSame('price_default_1', $e->priceId, 'the new default Price, not the archived one');
        } finally {
            \Stripe\ApiRequestor::setHttpClient(null);
        }
    }

    public function testSecondaryFailureWithoutANewPriceKeepsTheStoredState(): void
    {
        $fake = self::fakeStripe(['fail' => ['create:offer']]);
        \Stripe\ApiRequestor::setHttpClient($fake);
        try {
            $syncer = new ProductSyncer((new StripeClientFactory())->make('sk_test_unit'));
            $syncer->sync(new ProductSnapshot(
                entryId: 1, siteId: 1, name: 'Book', description: null, imageUrl: null,
                price: 1500, currency: 'GBP', taxCode: 'txcd_10302000', taxBehavior: 'exclusive',
                stripeProductId: 'prod_1', stripePriceId: 'price_old', syncedPrice: 1500, syncedCurrency: 'GBP', syncedTaxBehavior: 'exclusive',
                offerPrice: 900,
            ));
            self::fail('The offer Price failure should surface.');
        } catch (PartialSyncException $e) {
            self::assertSame('price_old', $e->priceId, 'the default Price is unchanged');
            self::assertNull($e->offerPriceId);
            self::assertNull($e->offerPrice, 'the offer is created on the next sync');
        } finally {
            \Stripe\ApiRequestor::setHttpClient(null);
        }
    }

    public function testTaxChangeWithAFailedSalePriceRecreatesItNextTime(): void
    {
        // Synced as exclusive with an offer and a sale. Tax behaviour switches to inclusive and
        // the sale Price create fails after the default and offer Prices were replaced.
        $fake = self::fakeStripe(['fail' => ['create:sale']]);
        \Stripe\ApiRequestor::setHttpClient($fake);
        $before = new ProductSnapshot(
            entryId: 1, siteId: 1, name: 'Book', description: null, imageUrl: null,
            price: 1500, currency: 'GBP', taxCode: 'txcd_10302000', taxBehavior: 'inclusive',
            stripeProductId: 'prod_1', stripePriceId: 'price_old', syncedPrice: 1500, syncedCurrency: 'GBP', syncedTaxBehavior: 'exclusive',
            offerPrice: 900, stripeOfferPriceId: 'price_offer_old', syncedOfferPrice: 900,
            salePrice: 1200, stripeSalePriceId: 'price_sale_old', syncedSalePrice: 1200,
        );
        try {
            (new ProductSyncer((new StripeClientFactory())->make('sk_test_unit')))->sync($before);
            self::fail('The sale Price failure should surface.');
        } catch (PartialSyncException $e) {
            self::assertSame('inclusive', $e->taxBehavior);
            self::assertNotSame('price_old', $e->priceId);
            self::assertNotSame('price_offer_old', $e->offerPriceId, 'the new offer Price is kept');
            self::assertSame(900, $e->offerPrice);
            self::assertSame('price_sale_old', $e->salePriceId, 'kept so the next sync archives it');
            self::assertNull($e->salePrice, 'no synced amount, so the next sync replaces it');
        }

        // The next sync, from the stored state, must create an inclusive sale Price.
        $fake->options = [];
        $fake->created = [];
        try {
            $result = (new ProductSyncer((new StripeClientFactory())->make('sk_test_unit')))->sync(new ProductSnapshot(
                entryId: 1, siteId: 1, name: 'Book', description: null, imageUrl: null,
                price: 1500, currency: 'GBP', taxCode: 'txcd_10302000', taxBehavior: 'inclusive',
                stripeProductId: 'prod_1', stripePriceId: $e->priceId, syncedPrice: $e->price, syncedCurrency: $e->currency, syncedTaxBehavior: $e->taxBehavior,
                offerPrice: 900, stripeOfferPriceId: $e->offerPriceId, syncedOfferPrice: $e->offerPrice,
                salePrice: 1200, stripeSalePriceId: $e->salePriceId, syncedSalePrice: $e->salePrice,
            ));
        } finally {
            \Stripe\ApiRequestor::setHttpClient(null);
        }
        self::assertSame(['sale:inclusive'], $fake->created, 'only the sale Price is recreated');
        self::assertNotSame('price_sale_old', $result->salePriceId);
        self::assertContains('price_sale_old', $fake->archived);
    }

    public function testFailedDefaultPriceSwitchIsUndoneAndRetriedByTheNextSync(): void
    {
        $snapshot = new ProductSnapshot(
            entryId: 1, siteId: 1, name: 'Book', description: null, imageUrl: null,
            price: 1500, currency: 'EUR', taxCode: 'txcd_10302000', taxBehavior: 'exclusive',
            stripeProductId: 'prod_1', stripePriceId: 'price_old', syncedPrice: 1500, syncedCurrency: 'GBP', syncedTaxBehavior: 'exclusive',
            salePrice: 1200, stripeSalePriceId: 'price_sale_gbp', syncedSalePrice: 1200,
        );
        $fake = self::fakeStripe(['fail' => ['switch']]);
        \Stripe\ApiRequestor::setHttpClient($fake);
        try {
            (new ProductSyncer((new StripeClientFactory())->make('sk_test_unit')))->sync($snapshot);
            self::fail('The default_price switch failure should surface.');
        } catch (\Stripe\Exception\ApiErrorException $e) {
            // Not partial: the stored state (price_old as default) still matches Stripe.
            self::assertNotInstanceOf(PartialSyncException::class, $e);
            self::assertSame(['price_default_1'], $fake->archived, 'the new Price that never became the default is archived');
        } finally {
            \Stripe\ApiRequestor::setHttpClient(null);
        }

        // The next sync, from the same stored state, makes the change again and finishes it.
        $fake = self::fakeStripe([]);
        \Stripe\ApiRequestor::setHttpClient($fake);
        try {
            $result = (new ProductSyncer((new StripeClientFactory())->make('sk_test_unit')))->sync($snapshot);
        } finally {
            \Stripe\ApiRequestor::setHttpClient(null);
        }
        self::assertSame('price_default_1', $result->priceId);
        self::assertSame('EUR', $result->currency);
        self::assertContains('price_old', $fake->archived);
    }

    public function testProductUpdatesNeverResendTheStoredDefaultPrice(): void
    {
        // Stripe rejects an archived Price as default_price. If a stored Price was archived by a
        // sync that didn't get to save its replacement, re-sending it would fail every later sync.
        $fake = self::fakeStripe([]);
        \Stripe\ApiRequestor::setHttpClient($fake);
        try {
            (new ProductSyncer((new StripeClientFactory())->make('sk_test_unit')))->sync(new ProductSnapshot(
                entryId: 1, siteId: 1, name: 'Book', description: null, imageUrl: null,
                price: 1500, currency: 'GBP', taxCode: 'txcd_10302000', taxBehavior: 'exclusive',
                stripeProductId: 'prod_1', stripePriceId: 'price_archived', syncedPrice: 1500, syncedCurrency: 'GBP', syncedTaxBehavior: 'exclusive',
            ));
        } finally {
            \Stripe\ApiRequestor::setHttpClient(null);
        }
        self::assertNotEmpty($fake->productUpdates);
        foreach ($fake->productUpdates as $params) {
            self::assertArrayNotHasKey('default_price', $params);
        }
    }

    /**
     * A Stripe HTTP client that creates Products and Prices. Operations listed in
     * options['fail'] ('create:default', 'create:offer', 'create:sale', 'switch') return 400.
     *
     * @param array{fail?: list<string>} $options
     */
    private static function fakeStripe(array $options): object
    {
        return new class($options) implements \Stripe\HttpClient\ClientInterface {
            public int $productCreates = 0;
            public int $priceCreates = 0;
            /** @var list<string> role:tax_behavior of each Price created */
            public array $created = [];
            /** @var list<string> */
            public array $archived = [];
            /** @var list<array<string, mixed>> params of each Product update */
            public array $productUpdates = [];

            public function __construct(public array $options)
            {
            }

            public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null)
            {
                $fail = $this->options['fail'] ?? [];
                $error = ['{"error":{"type":"invalid_request_error","message":"Rejected by test"}}', 400, []];
                $path = (string)parse_url($absUrl, PHP_URL_PATH);
                if ($path === '/v1/products') {
                    $this->productCreates++;
                    return ['{"id":"prod_new","object":"product","default_price":"price_default"}', 200, []];
                }
                if (str_starts_with($path, '/v1/products/')) {
                    $this->productUpdates[] = $params;
                    if (isset($params['default_price']) && !isset($params['name']) && in_array('switch', $fail, true)) {
                        return $error;
                    }
                    return ['{"id":"' . basename($path) . '","object":"product"}', 200, []];
                }
                if ($path === '/v1/prices') {
                    $nickname = strtolower((string)($params['nickname'] ?? ''));
                    $role = str_contains($nickname, 'offer') ? 'offer' : (str_contains($nickname, 'sale') ? 'sale' : 'default');
                    if (in_array('create:' . $role, $fail, true)) {
                        return $error;
                    }
                    $this->priceCreates++;
                    $this->created[] = $role . ':' . ($params['tax_behavior'] ?? '');
                    return ['{"id":"price_' . $role . '_' . $this->priceCreates . '","object":"price"}', 200, []];
                }
                if (str_starts_with($path, '/v1/prices/')) {
                    if (($params['active'] ?? null) === false || ($params['active'] ?? null) === 'false') {
                        $this->archived[] = basename($path);
                    }
                    return ['{"id":"' . basename($path) . '","object":"price"}', 200, []];
                }

                return ['{"error":{"type":"invalid_request_error","message":"Unexpected ' . $path . '"}}', 404, []];
            }
        };
    }

    public function testMoneyRejectsAmountsThatWouldOverflow(): void
    {
        self::assertSame(99_999_999_999_900, Money::toMinor('999999999999', 'GBP'));
        $this->expectException(\InvalidArgumentException::class);
        Money::toMinor('9999999999999', 'GBP');
    }

    private static function session(string $status, int $total): CheckoutSessionData
    {
        return CheckoutSessionData::fromStripeObject(\Stripe\Checkout\Session::constructFrom([
            'id' => 'cs_test_x',
            'payment_status' => $status,
            'amount_total' => $total,
        ]));
    }
}
