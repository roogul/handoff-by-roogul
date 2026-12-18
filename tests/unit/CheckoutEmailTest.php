<?php

declare(strict_types=1);

namespace roogul\handoff\tests\unit;

use PHPUnit\Framework\TestCase;
use roogul\handoff\domain\CheckoutEmail;
use roogul\handoff\domain\SetupReadiness;
use roogul\handoff\models\Settings;

final class CheckoutEmailTest extends TestCase
{
    public function testNormaliseAndValidate(): void
    {
        self::assertSame('a@b.com', CheckoutEmail::normalise('  A@B.com '));
        self::assertNull(CheckoutEmail::normalise(''));
        self::assertNull(CheckoutEmail::normalise(null));
        self::assertTrue(CheckoutEmail::isValid('a@b.com'));
        self::assertFalse(CheckoutEmail::isValid('not-an-email'));
        self::assertFalse(CheckoutEmail::isValid(null));
    }

    public function testCheckoutSessionExpiresAt(): void
    {
        $settings = new Settings();
        $settings->checkoutSessionExpiryMinutes = 0;
        self::assertNull($settings->checkoutSessionExpiresAt(1_700_000_000));

        $settings->checkoutSessionExpiryMinutes = 60;
        self::assertSame(1_700_000_000 + 3600, $settings->checkoutSessionExpiresAt(1_700_000_000));

        $settings->checkoutSessionExpiryMinutes = 20;
        self::assertNull($settings->checkoutSessionExpiresAt(1_700_000_000));
    }

    public function testAbandonedTagsAndWebhookList(): void
    {
        $settings = new Settings();
        $settings->abandonedCheckoutGhlTags = ' abandoned, cart-drop , ';
        self::assertSame(['abandoned', 'cart-drop'], $settings->abandonedCheckoutGhlTagList());
        self::assertContains('checkout.session.expired', SetupReadiness::requiredWebhookEvents());
    }
}
