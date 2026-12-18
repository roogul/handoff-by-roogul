<?php

declare(strict_types=1);

namespace roogul\handoff\domain;

/**
 * Pure readiness checklist for Handoff setup. No Craft dependencies.
 */
final class SetupReadiness
{
    public const STATUS_DONE = 'done';
    public const STATUS_TODO = 'todo';
    public const STATUS_WARN = 'warn';

    /** @return list<string> */
    public static function requiredWebhookEvents(): array
    {
        return [
            'checkout.session.completed',
            'checkout.session.async_payment_succeeded',
            'checkout.session.async_payment_failed',
            'checkout.session.expired',
            'charge.refunded',
            'charge.dispute.created',
        ];
    }

    /**
     * @param array{
     *   secretKeyPresent?: bool,
     *   webhookSecretPresent?: bool,
     *   probeOk?: bool,
     *   probeError?: ?string,
     *   taxStatus?: ?string,
     *   taxRegistrations?: int,
     *   termsOfServiceUrl?: ?string,
     *   webhookReceived?: bool,
     *   privateVolumeOk?: bool,
     *   digitalProductFieldPresent?: bool,
     *   syncedProductPresent?: bool,
     * } $state
     * @param array<string, string> $actionUrls Map of step id => URL
     * @return list<array{id: string, label: string, status: string, detail: string, actionUrl: ?string}>
     */
    public static function steps(array $state, array $actionUrls = []): array
    {
        $secretPresent = !empty($state['secretKeyPresent']);
        $probeOk = !empty($state['probeOk']);
        if ($secretPresent && $probeOk) {
            $secretStatus = self::STATUS_DONE;
            $secretDetail = 'Connected to Stripe.';
        } elseif ($secretPresent) {
            $secretStatus = self::STATUS_WARN;
            $secretDetail = ($state['probeError'] ?? null) ?: 'Secret key is set, but Stripe could not be reached. Use Test connection.';
        } else {
            $secretStatus = self::STATUS_TODO;
            $secretDetail = 'Set $STRIPE_SECRET_KEY and test the connection.';
        }
        $webhookSecretOk = !empty($state['webhookSecretPresent']);
        $webhookReceived = !empty($state['webhookReceived']);
        $taxOk = ($state['taxStatus'] ?? null) === 'active' && (int)($state['taxRegistrations'] ?? 0) >= 1;
        $tosOk = !empty($state['termsOfServiceUrl']);
        $volumeOk = !empty($state['privateVolumeOk']);
        $fieldOk = !empty($state['digitalProductFieldPresent']);
        $syncedOk = !empty($state['syncedProductPresent']);

        $definitions = [
            [
                'id' => 'secretKey',
                'label' => 'Stripe secret key',
                'status' => $secretStatus,
                'detail' => $secretDetail,
            ],
            [
                'id' => 'webhookSecret',
                'label' => 'Webhook signing secret',
                'status' => $webhookSecretOk ? self::STATUS_DONE : self::STATUS_TODO,
                'detail' => $webhookSecretOk
                    ? 'Webhook secret is configured.'
                    : 'Set $STRIPE_WEBHOOK_SECRET from the Stripe CLI or Dashboard endpoint.',
            ],
            [
                'id' => 'webhookReceived',
                'label' => 'Webhook delivery',
                'status' => $webhookReceived ? self::STATUS_DONE : self::STATUS_WARN,
                'detail' => $webhookReceived
                    ? 'At least one webhook event has been received.'
                    : 'No events yet. Add the endpoint in Stripe (or run stripe listen locally) and complete a test Checkout.',
            ],
            [
                'id' => 'stripeTax',
                'label' => 'Stripe Tax',
                'status' => $taxOk ? self::STATUS_DONE : self::STATUS_WARN,
                'detail' => $taxOk
                    ? 'Stripe Tax looks active with at least one registration.'
                    : 'Enable Stripe Tax and add the registrations you sell into.',
            ],
            [
                'id' => 'termsOfService',
                'label' => 'Terms of Service URL',
                'status' => $tosOk ? self::STATUS_DONE : self::STATUS_WARN,
                'detail' => $tosOk
                    ? 'Stripe business profile has a Terms of Service URL.'
                    : 'Set a Terms of Service URL in Stripe’s public business details so Checkout can show the waiver.',
            ],
            [
                'id' => 'privateVolume',
                'label' => 'Private download volume',
                'status' => $volumeOk ? self::STATUS_DONE : self::STATUS_TODO,
                'detail' => $volumeOk
                    ? 'A private volume is selected.'
                    : 'Create a volume whose filesystem has no public URLs, then choose it under Downloads.',
            ],
            [
                'id' => 'digitalProductField',
                'label' => 'Digital Product field',
                'status' => $fieldOk ? self::STATUS_DONE : self::STATUS_TODO,
                'detail' => $fieldOk
                    ? 'A Digital Product field is on at least one entry type.'
                    : 'Add a Digital Product field to an entry type you sell from.',
            ],
            [
                'id' => 'syncedProduct',
                'label' => 'Synced product',
                'status' => $syncedOk ? self::STATUS_DONE : self::STATUS_WARN,
                'detail' => $syncedOk
                    ? 'At least one product has synced to Stripe.'
                    : 'Save a product entry with a price and private file so it syncs to Stripe.',
            ],
        ];

        $steps = [];
        foreach ($definitions as $step) {
            $steps[] = [
                'id' => $step['id'],
                'label' => $step['label'],
                'status' => $step['status'],
                'detail' => $step['detail'],
                'actionUrl' => $actionUrls[$step['id']] ?? null,
            ];
        }

        return $steps;
    }

    /**
     * @param list<array{status: string}> $steps
     */
    public static function isComplete(array $steps): bool
    {
        foreach ($steps as $step) {
            if (($step['status'] ?? '') === self::STATUS_TODO) {
                return false;
            }
        }

        return true;
    }

    /**
     * Blocking setup items only (todo). Warnings (tax, ToS, first webhook, first sync) do not block "complete enough to sell" once secrets, volume, and field are done — but we still surface them.
     *
     * @param list<array{status: string}> $steps
     */
    public static function hasBlockingTodos(array $steps): bool
    {
        return !self::isComplete($steps);
    }
}
