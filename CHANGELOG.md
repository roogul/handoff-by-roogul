# Release Notes for Handoff by ROOGUL

## Unreleased

- **Cart.** A per-browser cart, held in the Craft session. Add products with `craft.handoff.addToCartForm(entry)` and check out the whole cart in one Stripe Checkout Session. Buy now still works alongside it. No migration.
- **Cart offer step.** New setting under Checkout: **Show the offer step before cart checkout**. When on, upsells from every cart item are offered before Stripe. Buy now keeps its own per-product offer step.
- Cart and checkout routes: `/handoff/cart` plus the `handoff-by-roogul/cart/*` actions. Templates: `handoff/cart` (site override) and the plugin fallback `handoff-by-roogul/cart`.
- Cart items are removed on the thanks page, but only the entries that the matching checkout bought. A buy-now purchase leaves other cart items in place.
- Cart is capped at 20 items. Quantities stay at one per product.
- **Sessions.** The Digital Product field has a **Product type** (Download or Session) and a **Session note**. Sessions need no file. Delivery is manual: the confirmation email, thanks page and order page show the session title and note, with no booking link. Scheduling is left to a CRM-side automation. Packs are separate products.
- Sessions and downloads cannot share a cart or checkout. Upsells only offer products of the same kind.
- **Session terms.** New Consent text under Settings, `sessionConsentText`. It is a placeholder that must be reviewed before selling sessions. Each order keeps a snapshot of the text it was sold under.
- Migration `1.5.0` adds `deliveryKind` and `deliveryNote` to the order lines table. Existing lines default to `download`.
- **GoHighLevel product tags.** The Digital Product field has a **GoHighLevel tags** input. Tags are snapshotted onto each order line at purchase, then added to the buyer's GoHighLevel contact together with the order-wide tags in settings. Only runs when GoHighLevel is enabled and the existing marketing-consent gate passes.
- GoHighLevel tags are now added with `POST /contacts/{id}/tags`, which appends and keeps tags the contact already has. Existing contacts are no longer updated with a `PUT`.
- Migration `1.6.0` adds `crmGhlTags` to the order lines table. Existing lines get no tags.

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
