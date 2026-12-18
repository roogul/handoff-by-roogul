<?php

declare(strict_types=1);

namespace roogul\handoff\stripe;

/**
 * The Checkout Session fields fulfilment is allowed to trust, after a fresh API retrieve.
 */
final class CheckoutSessionData
{
    /**
     * @param list<int> $entryIds
     * @param list<CheckoutSessionLine> $lines
     */
    public function __construct(
        public readonly string $id,
        public readonly string $paymentStatus,
        public readonly ?string $consent,
        public readonly ?int $created,
        public readonly ?string $email,
        public readonly ?string $paymentIntentId,
        public readonly ?string $customerId,
        public readonly int $amountSubtotal,
        public readonly int $amountTax,
        public readonly int $amountTotal,
        public readonly string $currency,
        public readonly ?int $entryId,
        public readonly ?int $siteId,
        public readonly ?string $consentTextVersion,
        public readonly array $entryIds,
        public readonly array $lines,
        public readonly ?int $lineAmount,
        public readonly ?string $lineDescription,
        public readonly bool $marketingOptIn = false,
        public readonly bool $adConsent = false,
        public readonly ?int $adConsentAt = null,
        /** False when Stripe reported more line items than were read, so some lines may be missing. */
        public readonly bool $linesComplete = true,
    ) {
    }

    /**
     * Whether the buyer owes nothing more: paid, or a zero-total checkout (for example a 100%
     * bundle discount or promotion code), which Stripe reports as no_payment_required.
     * 'unpaid' sessions (delayed payment methods) wait for checkout.session.async_payment_succeeded.
     */
    public function isSettled(): bool
    {
        return $this->paymentStatus === 'paid'
            || ($this->paymentStatus === 'no_payment_required' && $this->amountTotal === 0);
    }

    /**
     * @param iterable<object>|null $lineItems Every line item, when read separately from the
     *        session (the expanded `line_items` list holds only the first page)
     */
    public static function fromStripeObject(object $session, ?iterable $lineItems = null): self
    {
        $metadata = self::metadata($session);
        $paymentIntent = $session->payment_intent ?? null;
        $paymentIntentId = is_string($paymentIntent) ? $paymentIntent : ($paymentIntent->id ?? null);
        $customer = $session->customer ?? null;
        $customerId = is_string($customer) ? $customer : null;
        $consent = $session->consent->terms_of_service ?? null;

        $lines = [];
        $rawLines = $lineItems ?? ($session->line_items->data ?? []);
        $linesComplete = $lineItems !== null || ($session->line_items->has_more ?? false) !== true;
        if (is_iterable($rawLines)) {
            foreach ($rawLines as $line) {
                $price = $line->price ?? null;
                $priceId = is_string($price) ? $price : (isset($price->id) ? (string)$price->id : null);
                $unit = isset($price->unit_amount) ? (int)$price->unit_amount : null;
                $amount = $unit ?? (isset($line->amount_subtotal) ? (int)$line->amount_subtotal : null);
                $lines[] = new CheckoutSessionLine(
                    $priceId,
                    $amount,
                    isset($line->description) ? (string)$line->description : null,
                );
            }
        }

        $entryIds = self::entryIds($metadata);
        $first = $lines[0] ?? null;

        return new self(
            id: (string)$session->id,
            paymentStatus: (string)($session->payment_status ?? ''),
            consent: is_string($consent) ? $consent : null,
            created: isset($session->created) ? (int)$session->created : null,
            email: self::email($session),
            paymentIntentId: $paymentIntentId !== null ? (string)$paymentIntentId : null,
            customerId: $customerId,
            amountSubtotal: (int)($session->amount_subtotal ?? 0),
            amountTax: (int)($session->total_details->amount_tax ?? 0),
            amountTotal: (int)($session->amount_total ?? 0),
            currency: strtoupper((string)($session->currency ?? '')),
            entryId: isset($metadata['craftEntryId']) ? (int)$metadata['craftEntryId'] : ($entryIds[0] ?? null),
            siteId: isset($metadata['craftSiteId']) ? (int)$metadata['craftSiteId'] : null,
            consentTextVersion: isset($metadata['consentTextVersion']) ? (string)$metadata['consentTextVersion'] : null,
            entryIds: $entryIds,
            lines: $lines,
            lineAmount: $first?->amount,
            lineDescription: $first?->description,
            marketingOptIn: self::marketingOptIn($session, $metadata),
            adConsent: ($metadata['adConsent'] ?? null) === '1',
            adConsentAt: ($metadata['adConsent'] ?? null) === '1' && isset($metadata['adConsentAt']) && ctype_digit((string)$metadata['adConsentAt'])
                ? (int)$metadata['adConsentAt']
                : null,
            linesComplete: $linesComplete,
        );
    }

    /**
     * Prefill (customer_email) is available as soon as the session is created; customer_details
     * appears after the buyer reaches Checkout. Prefer details when both are present.
     */
    private static function email(object $session): ?string
    {
        $details = $session->customer_details->email ?? null;
        if (is_string($details) && trim($details) !== '') {
            return strtolower(trim($details));
        }
        $prefill = $session->customer_email ?? null;
        if (is_string($prefill) && trim($prefill) !== '') {
            return strtolower(trim($prefill));
        }

        return null;
    }

    /**
     * @param array<string, mixed> $metadata
     */
    private static function marketingOptIn(object $session, array $metadata): bool
    {
        $fromMeta = $metadata['marketingOptIn'] ?? null;
        if ($fromMeta === '1' || $fromMeta === 1 || $fromMeta === true || $fromMeta === 'true') {
            return true;
        }
        if ($fromMeta === '0' || $fromMeta === 0 || $fromMeta === false || $fromMeta === 'false') {
            return false;
        }

        // Legacy sessions that used Stripe custom_fields / promotions consent.
        $fields = $session->custom_fields ?? null;
        if (is_iterable($fields)) {
            foreach ($fields as $field) {
                $key = is_object($field) ? ($field->key ?? null) : (is_array($field) ? ($field['key'] ?? null) : null);
                if ($key !== 'marketing_opt_in') {
                    continue;
                }
                $dropdown = is_object($field) ? ($field->dropdown ?? null) : (is_array($field) ? ($field['dropdown'] ?? null) : null);
                $value = is_object($dropdown) ? ($dropdown->value ?? null) : (is_array($dropdown) ? ($dropdown['value'] ?? null) : null);
                if (is_string($value) && strcasecmp($value, 'yes') === 0) {
                    return true;
                }
            }
        }
        $promotions = $session->consent->promotions ?? null;

        return is_string($promotions) && strcasecmp($promotions, 'opt_in') === 0;
    }

    /**
     * @param array<string, mixed> $metadata
     * @return list<int>
     */
    private static function entryIds(array $metadata): array
    {
        $raw = (string)($metadata['craftEntryIds'] ?? '');
        if ($raw === '' && isset($metadata['craftEntryId'])) {
            return [(int)$metadata['craftEntryId']];
        }
        $ids = [];
        foreach (explode(',', $raw) as $part) {
            $part = trim($part);
            if ($part !== '' && is_numeric($part)) {
                $ids[] = (int)$part;
            }
        }

        return array_values(array_unique($ids));
    }

    /** @return array<string, mixed> */
    private static function metadata(object $session): array
    {
        $metadata = $session->metadata ?? [];
        if (is_object($metadata) && method_exists($metadata, 'toArray')) {
            /** @var array<string, mixed> $array */
            $array = $metadata->toArray();
            return $array;
        }
        if (is_array($metadata)) {
            return $metadata;
        }

        return [];
    }
}
