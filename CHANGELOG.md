# Release Notes for Handoff by ROOGUL

## 1.5.0 - 2026-12-18

CRM, cart checkout, and control-panel order tools. **Run migrations after updating** (`shop_order_lines.crmGhlAccountIds`). Add `checkout.session.expired` to the Stripe webhook endpoint.

- **Multiple GoHighLevel accounts.** Under **Settings → CRM**, admins can add more than one GHL account (each with its own access-token env var, location, tags and optional pipeline). Paid orders sync to every enabled account by default. On the Digital Product field, when two or more accounts exist, a product can override that and choose specific accounts. Account targets and tags are snapshotted on the order line at purchase. Existing single-account settings migrate automatically into the first account.
- **Cart email → Stripe.** The cart checkout form collects an email and sends it to Stripe as `customer_email` so Checkout is prefilled. Required when abandoned-checkout recovery is on.
- **Checkout session expiry.** Under **Settings → Checkout**, choose how long a Stripe Checkout Session stays open (Stripe default 24 hours, or 30 minutes–24 hours). Sets `expires_at` on every new session.
- **Abandoned checkout → GoHighLevel.** When enabled, `checkout.session.expired` upserts the buyer in every enabled GHL account and applies the abandoned tags (no opportunities). Respects CRM marketing-consent rules.
- **Control panel order tools.** On an order’s edit page, admins with **Manage orders** can update the buyer email (used for resend and delivery emails; Stripe is unchanged). Anyone who can view orders can copy the buyer “your order” URL, and download any file on the order without using the buyer’s download credit. Admin downloads still watermark PDFs when watermarking is on. Expired or revoked grants remain downloadable for support.

## 1.4.2 - 2026-12-16

- **Every PDF is watermarked.** A product with several PDFs stamps each of them, and an order with several products stamps every PDF on every product. 1.4.1 stamped only the first PDF on a product and served the rest as stored. Files that are not PDFs, PDFs over 25 MB, and PDFs that fail to stamp are still served as the original file. No migration.

## 1.4.1 - 2026-12-16

- **Only the first PDF in a product is watermarked.** When a product includes more than one file, the watermark is applied to the first PDF only. Later PDFs download as the original file. File order is the order on the Digital Product field. A non-PDF listed above the first PDF is skipped, and that next PDF is the one stamped. A product with a single file is unchanged. Each product in an order is treated separately. No migration.

## 1.4.0 - 2026-12-04

Security and throughput release. **Run migrations after updating.** Run a queue worker in production (see README → Production and high volume).

**If you override `templates/handoff/cart.twig`:** items whose Stripe price is still syncing are now in a separate `pendingItems` list, not in `items`. Render them with a Remove button, as the bundled template does, or buyers won't see why checkout is refused. The refusal message names the items either way.

### Watermarking

- **Watermark pages.** Under **Settings → Downloads**, admins can choose which pages of a downloaded PDF are watermarked: every page (the default), single pages, comma-separated lists, or ranges (e.g. `1, 3-5, 8`). The same **Watermark pages** field is available per product on the Digital Product field and overrides the global setting; enter `all` to watermark every page for a product whose global setting is restricted. Pages that aren't selected are copied unchanged. Invalid entries are rejected when settings or products are saved.

### Security

- **Fixed: anyone could open another buyer's order and download their files from the thanks page.** The `session_id` on `/thanks` and the order-status endpoint was passed through Craft's query syntax, so `session_id=*`, `session_id=0`, `:notempty:` or a prefix like `cs_live_a*` matched other buyers' orders, showing their email, items and working download links. Order lookups by Checkout Session, payment intent, email and access token now match the value exactly, and `session_id` must look like a Stripe Checkout Session ID.
- **Fixed: public resend accepted wildcards.** An address like `*@gmail.com` queued a delivery email for every matching order. The address must now match exactly.
- **Thanks page access is now tied to the buyer.** It shows order details and download links only to the browser that started the checkout (for 24 hours, using a signed `handoff_thanks` cookie), or while the order is under an hour old. An older Checkout Session ID taken from history, logs or analytics no longer unlocks downloads, and the order-status endpoint follows the same rules. Thanks-page download links expire when the visitor's access ends. Download links are no longer shown for orders held for review, except orders delivered with unmatched Stripe lines, whose links were already emailed. A rate-limited thanks visit now returns `429` with `Retry-After` (the seconds left in the limit window) and still clears the cart. Its page waits that long and reloads once, instead of polling. Custom `successTemplate` templates that copied the polling script should do the same using the new `retryAfter` variable (0 when not limited).
- Thanks, order and download-error pages send `Referrer-Policy: no-referrer`.
- **Fixed: control panel users without order permissions could list and export orders** through Craft's element index, including bearer-token hashes, sealed tokens and Checkout Session IDs. Every Craft endpoint that takes an element type (element index, selector, index settings, element search, render-elements, relational fields, condition rules) now refuses orders to users without **View orders** or **Manage orders**, and order queries from those endpoints return nothing for them, even with the plugin disabled. Exports use a new **Orders** exporter with an explicit column list that leaves out credentials, and `Order::toArray()` no longer includes them. Orders can no longer be referenced with `{order:…}` reference tags.
- Rate limits now use fixed windows (a window always ends on time) and an atomic check-and-increment, so bursts of concurrent requests can no longer slip past them. The offer page now shares the checkout limit when it creates a Stripe session.
- A discount is switched off while it syncs to Stripe, and stays off if the sync fails, rather than applying its previous coupon under the new rule. The previous coupon is deleted from Stripe either way.
- Products whose synced Stripe Price no longer matches the price, sale price or currency on the site can't be checked out until the sync job has run. This includes a sale added for the first time. Meanwhile they stay in buyers' carts, listed as "Price updating" with a Remove button (in the bundled cart template), and checkout is refused with a message naming them until the sync has run. A cart holding only such items shows "Price updating" instead of a subtotal. Items that are no longer available are reported before items still updating. If the sync hasn't caught up 15 minutes after the entry's last save (failed job, stopped queue), the product is withdrawn and dropped from carts. The Digital Product field shows "Price changed" while it waits. The same applies to stale Offer prices for upsells.
- Changing **Tax behaviour** queues a re-sync of every product, whether it's saved in the control panel (including the first time settings are saved) or deployed through project config (`craft up`, `project-config/apply`). The job is queued once the change has been saved, and reads the saved setting when it runs, so a long-running queue runner that loaded the old value still re-syncs correctly. Re-sync jobs are de-duplicated (a second one isn't queued while one is waiting, or while its product syncs are still queued); the product syncs run after delivery emails and admin alerts, and are skipped if the product has caught up by then. A change no handler saw (for example, deployed while the plugin was disabled and then enabled through project config) is caught after the next request once project config has changed, and by Craft's garbage collection. The re-sync job fails, and can be retried, if any product couldn't be queued. Health shows how many products are still on the old tax behaviour. If you set `taxBehavior` in `config/handoff-by-roogul.php` (or in `pluginConfigs`), run `php craft handoff-by-roogul/sync` after changing it.
- CRM error messages no longer include full API response bodies.

### Reliability and throughput

- **Fixed: carts with more than 10 items were charged in full but only the first 10 items were delivered.** Fulfilment now reads every Stripe line item. If the line count still doesn't match, the order is delivered for the lines it could match, flagged for review, and the admins are alerted.
- **Fixed: 100%-off checkouts** (bundle discounts or promotion codes, `no_payment_required`) were never fulfilled. They are now fulfilled like paid orders.
- **Fixed: an order-reference collision failed fulfilment** instead of retrying with a new reference, and in Incrementing mode could block every later order. References are checked before saving and a collision now retries correctly.
- Fulfilment retries its transaction on database deadlocks and lock-wait timeouts, and order search indexing is always queued rather than written inside the transaction.
- **Fixed: if queueing the delivery email failed after an order was saved** (queue down, or a CRM event listener threw), Stripe's retry found the order and did nothing, so the buyer never got their links. The follow-up work an order owes (delivery email, admin alert, CRM event and sync, ad conversions) is now stored with the order in the same transaction, and each item is cleared once queued. If one fails, the others still run, the webhook fails with the reason (shown under Health), and Stripe's retry queues only what is still owed. A crash between queueing and clearing can queue an item a second time; a repeated delivery email reuses the links already sent. `Crm::EVENT_AFTER_FULFIL` listeners still run at most once: an exception there is logged and doesn't fail the webhook. On a retry, the delivery email is skipped if the links were already issued (for example by a resend) or every download has been revoked and the order has no session item, and the email, CRM and ad conversions are skipped if the order has since been refunded in full or disputed. The webhook error names the item that is still owed. A first delivery email leaves out downloads revoked since the order was placed.
- Concurrent deliveries of the same Stripe event are claimed atomically. A duplicate that arrives mid-processing gets `409`, so Stripe retries it later.
- Stripe API calls time out after 20 s (connect 5 s) instead of stripe-php's 80 s, and retry twice on network errors, 409, 429 and 5xx. Every create call sends an idempotency key, so a network retry never creates a duplicate Product, Price, coupon or Checkout Session. If a product sync fails after Stripe created the Product or a new Price, their IDs are kept with the error, so the next sync carries on instead of creating another Product or Price, and an offer or sale Price created before the failure is reused. If switching the Product's default Price fails, the new Price is archived and the next sync makes the change again. Only one sync or archive of a product runs at a time; a second waits and runs once the first has finished, and an archive is skipped if the product was re-enabled meanwhile. A sync re-reads the entry before saving its result, so an edit made while Stripe was being called isn't overwritten, and if the entry was disabled, deleted or made unsellable in that time (including during its first sync, before it had a Stripe Product to archive), the sync archives the Product (a product counts as for sale while any site it's live in sells it). After creating a Product, a sync checks once more a minute later, in case that change was still being saved. `handoff-by-roogul/sync` now skips a second Digital Product field in the same field layout. Only the first is sold, and the command used to sync the first field's product under the second's record. If saving the sync record fails after Stripe has changed, the new Stripe IDs are kept with the error. An old Price that couldn't be archived stays active in Stripe, unused, and is logged as a warning. Any sync failure, not only a Stripe API error, now marks the product as errored in the control panel. stripe-php's HTTP client is shared per process, so the timeouts also apply to other Stripe integrations in the same process that haven't set their own.
- Brevo and GoHighLevel requests time out after 10 s (connect 5 s).
- Delivery emails retry up to three more times (after 1, 5 and 15 minutes) on a send failure, reusing the links already sent. Rotating links for a control panel resend is all-or-nothing, and a resend whose rotation failed rotates again on retry. The admin "Delivery failed" alert is sent only after the last attempt, or when a retry can't be queued. A failure to queue the "New order" notice no longer marks the delivery as failed.
- Admin alerts run at a lower queue priority than customer delivery emails.
- `HEAD` requests to download links no longer use up a download. PDFs get no `Content-Length` on `HEAD`, because a watermarked copy differs in size.
- Processed webhook rows older than 90 days are deleted during Craft's garbage collection.
- Fixed: fixed-amount discounts could not be saved (type error). Prices and fixed discounts above 2,147,483,647 minor units (what the database columns hold) now fail validation instead of failing the database write. Stripe accepts amounts above 8 digits (99,999,999 minor units) only for some payment methods, mostly cards; Checkout then offers only those.
- **Fixed: an order whose total was above 2,147,483,647 minor units** (possible with several high-priced items in IDR or COP, or with exclusive tax) was charged but never created: the order amount columns were 32-bit, so the insert failed on every Stripe retry. Order subtotal, tax and total, and order-line prices, are now 64-bit.
- Fixed: the order and thanks pages showed the same download twice when two order lines delivered the same file, and compared download expiry in the server's timezone instead of UTC.
- The Orders exporter loads product titles once per 500 orders instead of once per order, and returns an empty export (not an error) when Craft's query can't match anything.
- Rotating download links no longer re-indexes the order for search inside the rotation transaction, which could deadlock two queue workers.
- Rate limiting counts without its lock, instead of failing the request, when the lock backend is unavailable.
- Fixed: PDF downloads failed with a 404 when watermarking was on but FPDI wasn't installed. The original file is served instead.
- Migration `m261203_120000_order_pending_effects` adds `shop_orders.pendingEffects`.
- Migration `m261203_130000_wide_order_amounts` changes `shop_orders.amountSubtotal`, `amountTax` and `amountTotal`, and `shop_order_lines.priceSnapshot`, to `BIGINT`. On large order tables this rewrites the tables, so run it at a quiet time.
- Migration `m261203_100000_concurrency_hardening` adds `shop_webhook_events.claimedAt` and an index on `dateCreated`, creates the order-sequence row, and adds explicit order-line and download indexes where the database didn't create them for the foreign keys.
- README: new **Production and high volume** section covering the queue worker, proxy IP headers, PHP-FPM sizing and rate limits.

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
