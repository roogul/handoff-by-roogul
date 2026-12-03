# Release Notes for Handoff by ROOGUL

## 1.3.0 - 2026-12-03

- **Cart bundle discounts.** New **Discounts** section in Handoff's CP navigation. Admins can create multi-buy / bundle rules specifying eligible products (or any product), required quantity, discount type (percentage or fixed amount), and whether the discount applies to eligible products only or the entire cart.
- Rules sync automatically to Stripe Coupons on save (with `applies_to.products` when scoped to eligible products) and apply automatically in the cart and at Stripe Checkout. When multiple rules match a cart, the highest saving is applied. **Run migrations after updating** (`shop_discounts` table).
- **Optional PDF watermarking.** Under **Settings → Downloads**, admins can enable PDF watermarking, set the watermark text (supporting `{orderReference}`), and choose the layout: footer, header, or a diagonal across the page at 75% opacity. All three (on/off, layout, and text) can be overridden per product on the Digital Product field. Watermarked PDFs are stamped on demand via FPDI/FPDF (up to 15 MB) and cached in Craft's runtime directory for 7 days; unsupported or oversized PDFs fall back cleanly to the original file.

## 1.2.4 - 2026-12-02

- **Old storefront paths return 404 once the path is changed.** When **Storefront path** is set to something other than `handoff`, the original `/handoff/…` URLs (thanks, offer, cart, resend, and the order and download-denied pages) now return a 404. Previously Craft rendered any matching `templates/handoff/` override directly, so those pages loaded empty of data.

## 1.2.3 - 2026-11-30

- **Configurable storefront path.** Under **Settings → Checkout**, admins can change the URL prefix for the cart, offer, thanks, resend, order and download pages from `handoff` to something like `shop` or `ecom`. The setting is validated: one word of letters, numbers and hyphens, up to 32 characters, not a reserved Craft or web-server segment, and not the same as an entry section's URL prefix. The plugin's site URL rules and every link it generates (Stripe return URLs, emails, order page, download links) use the new path. Twig templates can use `craft.handoff.url('resend')`. Template names such as `handoff/offer` are unchanged, so template overrides keep working.
- **Changing the path affects existing links.** Pages and emails already sent under the old path stop resolving once the path is changed. The plugin doesn't add redirects. Update any CDN or Blitz exclusions to match the new path. The default stays `handoff`, so nothing changes until an admin edits the setting.

## 1.2.2 - 2026-11-30

- **Configurable order numbers.** Under **Settings → Checkout**, admins can now set a custom order number prefix (or leave it blank) and choose between **Random** (default, e.g. `RGL-7K3F9Q`) and **Incrementing** (e.g. `JP-0001`) with a configurable starting number and zero-padding. Incrementing numbers use a locked database sequence (`shop_order_sequences`) and widen `shop_orders.reference` to 32 characters. **Run migrations after updating.** Existing orders are unchanged.

## 1.2.1 - 2026-11-30

- **Fixed delivery emails failing with MySQL error 1366 (`Incorrect string value`) on `accessTokenCipher` / `tokenCipher`.** `Secret::seal()` now base64-encodes ciphertext before storing it in `utf8mb4` `text` columns, and `Secret::open()` decodes it on read (falling back to `null` for any unreadable value so resend issues fresh links cleanly). No migration required.

## 1.2.0 - 2026-11-30

- **Server-side ad conversions.** After a paid order is fulfilled, the plugin can send a `Purchase` event to the Meta Conversions API and a `purchase` event to GA4 (Measurement Protocol, which Google Ads can import as a key event). Configure it under **Settings → Ads**. Credentials are environment variables.
- **Consent-gated.** Nothing is sent unless the buyer's consent cookie granted the marketing category when checkout started. The decision and the time of the buyer's choice are stored on the order, and an older consent version no longer counts. Without consent no request is made to either platform, and the skip is logged. Follows Consent by ROOGUL automatically when it is installed.
- Hashed email (SHA-256), `fbp`/`fbc`, GA client and session IDs, IP address and user agent are sent for consenting buyers. Browser identifiers are held in a private table and deleted once sent. They are never written to Stripe. Meta is sent with Limited Data Use off, and GA4 with `ad_user_data` and `ad_personalization` set to `GRANTED`.
- **Audit trail.** Every send attempt is recorded per order (platform, outcome, HTTP status) and shown on the order page. Transient failures retry twice. A permanent failure emails the admin recipients once every six hours per platform.
- Orders gain `adConsent` and `adConsentAt`. New tables `shop_ad_contexts` and `shop_ad_events`. **Run migrations after updating.** Existing orders count as "no consent", so nothing is ever sent retroactively.
- New unit tests for consent parsing, identifier validation, hashing, both payloads, and adapter response handling.
- Not included: Google Ads API upload with `gclid` and enhanced conversions, refund adjustments, and US state-law Limited Data Use.

## 1.1.1 - 2026-11-27

- **Mixed checkouts & upsells.** Sessions and downloads can now be combined in the offer step, cart, and Stripe Checkout (e.g. upselling a session on a download product). Mixed checkouts combine the download waiver and session terms into one acceptance message and snapshot it onto the order.
- Updated thanks page, order page, and delivery email templates to display mixed download + session orders cleanly.
- **Upsells without an Offer price.** Any purchasable product can now be attached under **Offer upsells**. It is offered at its regular or sale price when no Offer price is set. Setting an Offer price still overrides it, and that price must have synced to Stripe first. Previously these products were hidden from the offer step.
- Checkout no longer drops a chosen extra silently. If an extra can't be priced, the buyer sees an error instead of being charged without it.
- New Twig helper `craft.handoff.upsellPrice(entry)` (and `upsellAmount`), which returns the price an entry is offered at as an upsell.

## 1.1.0 - 2026-11-26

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
