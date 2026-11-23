# Release Notes for Handoff by ROOGUL

## 1.0.1 - 2026-11-23

Security hardening after Plugin Store launch:

- Thanks-page downloads use a short-lived HMAC gate instead of the Stripe Checkout `session_id`.
- Public resend reuses sealed delivery links and no longer rotates buyer tokens (CP resend still rotates for lost-link recovery).
- Delivery queue jobs store only `orderId` / flags — raw bearer tokens are minted inside the worker.
- Rate limits on checkout, order status polling, downloads, and resend.
- Migration `1.4.0` adds encrypted token cipher columns for link reuse.

## 1.0.0 - 2026-11-19

First release of **Handoff by ROOGUL** (`roogul/handoff-by-roogul`).

- Digital Product field with Stripe Product/Price sync, hosted Checkout, webhook fulfilment, orders, expiring downloads, delivery email, magic-link order page, and resend.
- UK/EU consumer waiver on Checkout; refunds and disputes revoke downloads.
- One-shot **offer step** with per-product offer prices and multi-line Checkout / fulfilment.
- Per-product **sales**: sale price, enable switch, optional start/end; separate Stripe sale Price; Twig helpers (`price`, `compareAtPrice`, `isOnSale`).
- **Setup** checklist, copyable webhook URL/events, Health tab.
- **CRM** tab: optional Brevo and/or GoHighLevel after fulfilment; marketing opt-in on buy/offer forms; `Crm::EVENT_AFTER_FULFIL`.
- Control panel orders index and settings; Twig `craft.handoff`; storefront `/handoff/*`.
