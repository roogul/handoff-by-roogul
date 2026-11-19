# Release Notes for Handoff by ROOGUL

## 1.0.0 - 2026-11-19

First release of **Handoff by ROOGUL** (`roogul/handoff-by-roogul`).

- Digital Product field with Stripe Product/Price sync, hosted Checkout, webhook fulfilment, orders, expiring downloads, delivery email, magic-link order page, and resend.
- UK/EU consumer waiver on Checkout; refunds and disputes revoke downloads.
- One-shot **offer step** with per-product offer prices and multi-line Checkout / fulfilment.
- Per-product **sales**: sale price, enable switch, optional start/end; separate Stripe sale Price; Twig helpers (`price`, `compareAtPrice`, `isOnSale`).
- **Setup** checklist, copyable webhook URL/events, Health tab.
- **CRM** tab: optional Brevo and/or GoHighLevel after fulfilment; marketing opt-in on buy/offer forms; `Crm::EVENT_AFTER_FULFIL`.
- Control panel orders index and settings; Twig `craft.handoff`; storefront `/handoff/*`.
