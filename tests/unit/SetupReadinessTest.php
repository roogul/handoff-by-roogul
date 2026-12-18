<?php

declare(strict_types=1);

namespace roogul\handoff\tests\unit;

use PHPUnit\Framework\TestCase;
use roogul\handoff\domain\SetupReadiness;

final class SetupReadinessTest extends TestCase
{
    public function testRequiredWebhookEventsAreStable(): void
    {
        self::assertSame([
            'checkout.session.completed',
            'checkout.session.async_payment_succeeded',
            'checkout.session.async_payment_failed',
            'checkout.session.expired',
            'charge.refunded',
            'charge.dispute.created',
        ], SetupReadiness::requiredWebhookEvents());
    }

    public function testEmptyStateHasBlockingTodos(): void
    {
        $steps = SetupReadiness::steps([]);
        $byId = $this->index($steps);

        self::assertSame(SetupReadiness::STATUS_TODO, $byId['secretKey']['status']);
        self::assertSame(SetupReadiness::STATUS_TODO, $byId['webhookSecret']['status']);
        self::assertSame(SetupReadiness::STATUS_WARN, $byId['webhookReceived']['status']);
        self::assertSame(SetupReadiness::STATUS_WARN, $byId['stripeTax']['status']);
        self::assertSame(SetupReadiness::STATUS_WARN, $byId['termsOfService']['status']);
        self::assertSame(SetupReadiness::STATUS_TODO, $byId['privateVolume']['status']);
        self::assertSame(SetupReadiness::STATUS_TODO, $byId['digitalProductField']['status']);
        self::assertSame(SetupReadiness::STATUS_WARN, $byId['syncedProduct']['status']);
        self::assertFalse(SetupReadiness::isComplete($steps));
        self::assertTrue(SetupReadiness::hasBlockingTodos($steps));
    }

    public function testSecretKeyWarnsWhenPresentButProbeFails(): void
    {
        $steps = SetupReadiness::steps([
            'secretKeyPresent' => true,
            'probeOk' => false,
            'probeError' => 'Invalid API Key provided',
        ]);
        $byId = $this->index($steps);

        self::assertSame(SetupReadiness::STATUS_WARN, $byId['secretKey']['status']);
        self::assertStringContainsString('Invalid API Key', $byId['secretKey']['detail']);
        // Other required steps are still todo, so setup is incomplete.
        self::assertFalse(SetupReadiness::isComplete($steps));
    }

    public function testRequiredStepsDoneMeansCompleteEvenWithWarnings(): void
    {
        $steps = SetupReadiness::steps([
            'secretKeyPresent' => true,
            'probeOk' => true,
            'webhookSecretPresent' => true,
            'privateVolumeOk' => true,
            'digitalProductFieldPresent' => true,
            // remaining stay as warnings
            'webhookReceived' => false,
            'taxStatus' => 'pending',
            'taxRegistrations' => 0,
            'termsOfServiceUrl' => null,
            'syncedProductPresent' => false,
        ], [
            'privateVolume' => 'https://example.test/downloads',
        ]);
        $byId = $this->index($steps);

        self::assertSame(SetupReadiness::STATUS_DONE, $byId['secretKey']['status']);
        self::assertSame(SetupReadiness::STATUS_DONE, $byId['webhookSecret']['status']);
        self::assertSame(SetupReadiness::STATUS_DONE, $byId['privateVolume']['status']);
        self::assertSame(SetupReadiness::STATUS_DONE, $byId['digitalProductField']['status']);
        self::assertSame(SetupReadiness::STATUS_WARN, $byId['webhookReceived']['status']);
        self::assertSame(SetupReadiness::STATUS_WARN, $byId['stripeTax']['status']);
        self::assertSame('https://example.test/downloads', $byId['privateVolume']['actionUrl']);
        self::assertTrue(SetupReadiness::isComplete($steps));
        self::assertFalse(SetupReadiness::hasBlockingTodos($steps));
    }

    public function testFullyReadyMarksEveryStepDone(): void
    {
        $steps = SetupReadiness::steps([
            'secretKeyPresent' => true,
            'probeOk' => true,
            'webhookSecretPresent' => true,
            'webhookReceived' => true,
            'taxStatus' => 'active',
            'taxRegistrations' => 2,
            'termsOfServiceUrl' => 'https://example.com/terms',
            'privateVolumeOk' => true,
            'digitalProductFieldPresent' => true,
            'syncedProductPresent' => true,
        ]);

        foreach ($steps as $step) {
            self::assertSame(SetupReadiness::STATUS_DONE, $step['status'], $step['id']);
        }
        self::assertTrue(SetupReadiness::isComplete($steps));
    }

    /**
     * @param list<array{id: string, status: string, detail: string, actionUrl: ?string}> $steps
     * @return array<string, array{id: string, status: string, detail: string, actionUrl: ?string}>
     */
    private function index(array $steps): array
    {
        $out = [];
        foreach ($steps as $step) {
            $out[$step['id']] = $step;
        }

        return $out;
    }
}
