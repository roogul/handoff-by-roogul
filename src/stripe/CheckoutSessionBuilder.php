<?php

declare(strict_types=1);

namespace roogul\handoff\stripe;

/**
 * Checkout Session parameters. Stripe remains the source of truth for tax, promos, and consent UI.
 * Marketing opt-in is collected on the Craft buy/offer forms and carried in metadata — not as a
 * Stripe custom field or promotions consent (country-restricted / poor UX beside the waiver).
 */
final class CheckoutSessionBuilder
{
    /** @return array<string, mixed> */
    public function params(CheckoutRequest $request): array
    {
        $entryIds = array_map(static fn(CheckoutLine $line) => (string)$line->entryId, $request->lines);
        $metadata = [
            'craftEntryId' => (string)$request->entryId,
            'craftSiteId' => (string)$request->siteId,
            'consentTextVersion' => $request->consentTextVersion,
            'craftEntryIds' => implode(',', $entryIds),
            'marketingOptIn' => $request->marketingOptIn ? '1' : '0',
            // A flag and a timestamp only. Browser identifiers never go into Stripe metadata.
            'adConsent' => $request->adConsent ? '1' : '0',
        ];
        if ($request->adConsent && $request->adConsentAt !== null) {
            $metadata['adConsentAt'] = (string)$request->adConsentAt;
        }

        $lineItems = [];
        foreach ($request->lines as $line) {
            $lineItems[] = [
                'price' => $line->stripePriceId,
                'quantity' => 1,
            ];
        }

        $params = [
            'mode' => 'payment',
            'line_items' => $lineItems,
            'automatic_tax' => ['enabled' => true],
            'customer_creation' => 'if_required',
            'consent_collection' => [
                'terms_of_service' => 'required',
            ],
            'custom_text' => [
                'terms_of_service_acceptance' => [
                    'message' => $request->consentMessage,
                ],
            ],
            'success_url' => $request->successUrl,
            'cancel_url' => $request->cancelUrl,
            'metadata' => $metadata,
            'payment_intent_data' => [
                'metadata' => $metadata,
            ],
        ];

        if ($request->customerEmail !== null && $request->customerEmail !== '') {
            $params['customer_email'] = $request->customerEmail;
        }

        if ($request->expiresAt !== null && $request->expiresAt > time()) {
            $params['expires_at'] = $request->expiresAt;
        }

        // Stripe does not allow discounts and allow_promotion_codes on the same Checkout Session.
        if ($request->stripeCouponId !== null && $request->stripeCouponId !== '') {
            $params['discounts'] = [
                ['coupon' => $request->stripeCouponId],
            ];
        } elseif ($request->allowPromotionCodes) {
            $params['allow_promotion_codes'] = true;
        }

        return $params;
    }
}
