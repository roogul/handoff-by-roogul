# Handoff by ROOGUL

Sell ebooks and digital downloads with Stripe Checkout.

This is a Craft 5 plugin for sites that sell a few downloadable products. It is not a replacement for a full commerce system: there is no shipping, no stock, and no customer accounts. Buyers can buy one product straight away, or add several to a per-browser cart and check out together. Stripe is the source of truth for money, tax, receipts, promotion codes, and refunds. Craft owns the catalogue and decides who can download which file.

**This plugin is not legal advice.** The cancellation waiver is a starting point for UK digital-content sales. You are responsible for your own terms, and for configuring Stripe Tax and the Terms of Service URL.

Licensed under MIT. Requires Craft `^5.0` and PHP `^8.2`.

## Install

```bash
composer require roogul/handoff-by-roogul
php craft plugin/install handoff-by-roogul
```

In the Craft project's `.env`:

```
STRIPE_SECRET_KEY=
STRIPE_WEBHOOK_SECRET=

# Optional — Handoff → Settings → CRM
BREVO_API_KEY=
GHL_ACCESS_TOKEN=
```

See `.env.example`. The control panel stores those names (`$STRIPE_SECRET_KEY`), never the key itself.

After install (or when you open plugin settings), you land on **Handoff → Settings → Setup**. That checklist tracks the same steps below. Required items must be done before selling; recommended items (Tax, Terms of Service, first webhook, first sync) stay visible as warnings.

## Setup checklist

The Setup tab mirrors this list:

1. **Stripe secret key** — set `$STRIPE_SECRET_KEY`, confirm the test/live badge, use **Test connection**.
2. **Webhook signing secret** — set `$STRIPE_WEBHOOK_SECRET` from the Stripe CLI or Dashboard endpoint.
3. **Webhook delivery** — paste the webhook URL from Setup/Stripe into Stripe (or `stripe listen` locally) and subscribe to the listed events.
4. **Stripe Tax** — enable Tax and add the registrations you sell into. Every Checkout Session turns `automatic_tax` on.
5. **Terms of Service URL** — set it in Stripe’s public business details so Checkout can show the cancellation waiver.
6. **Private download volume** — filesystem with public URLs off; choose it under **Downloads**.
7. **Digital Product field** — add it to an entry type you sell from.
8. **Synced product** — save a product with a price above zero and a private file so Stripe gets a Product + Price.

Also turn on Stripe’s “Successful payments” receipt. The plugin email only delivers downloads.

Local forwarding:

```bash
stripe listen --forward-to https://<project>.ddev.site/handoff-by-roogul/webhook
```

Put the printed `whsec_…` in `.env` as `STRIPE_WEBHOOK_SECRET`.

Webhook events to subscribe to:

- `checkout.session.completed`
- `checkout.session.async_payment_succeeded`
- `checkout.session.async_payment_failed`
- `charge.refunded`
- `charge.dispute.created`

Test cards: `4242 4242 4242 4242` (success), `4000 0000 0000 3220` (3DS), `4000 0000 0000 9995` (declined). Prefer a real Checkout over `stripe trigger` when you want to see tax, consent, and totals.

Re-sync the catalogue after switching between test and live keys:

```bash
php craft handoff-by-roogul/sync
```

## Catalogue

1. Create a filesystem with **public URLs turned off**, and a volume that uses it (Setup step 6).
2. Choose that volume under **Handoff → Settings → Downloads**. A volume whose files have public URLs is rejected.
3. Add a **Digital Product** field to an entry type. Set a catalogue price above zero. For a **Download**, add at least one file from the private volume. For a **Session**, no file is needed (see Sessions below). Optional **sale** (price, enable switch, start/end) sits on the field; tax code, download limits, **offer price**, and **offer upsells** live under Advanced.
4. Save the entry. Sync runs in the queue, so a Stripe outage does not block the save. The field shows the Stripe product id, any error, and a link to the Dashboard.

### Offer upsells

Buy now can open a one-shot **offer step** (`/handoff/offer`) before Stripe Checkout:

1. On an add-on product, set an **Offer price** lower than its catalogue price and save so Stripe syncs a second Price.
2. On the primary product, choose that add-on under **Offer upsells**.
3. `craft.handoff.buyForm` posts to `handoff-by-roogul/checkout/start`. If the primary has valid upsells, the buyer lands on the offer page; otherwise Checkout starts immediately.
4. Selected upsells use their offer Stripe Price. The primary always uses the catalogue Price. Server-side allowlisting ignores anything not configured on the primary.

### Cart

Two purchase paths run side by side. Pick one per button in your template:

- **Buy now** (`craft.handoff.buyForm`) goes to the offer step for that product, then Stripe Checkout. Only that product is bought.
- **Add to cart** (`craft.handoff.addToCartForm`) adds the product to the buyer's cart. The buyer checks out from `/handoff/cart`, and every cart item goes into one Stripe Checkout Session.

The cart is held in the browser's session. There are no customer accounts, so it does not follow the buyer to another device. It holds up to 20 items. Quantity is always one per product, so a product can only be in the cart once.

Buy now leaves other cart items alone. Cart items are removed only when the thanks page is reached for a checkout that bought them, so a cancelled Checkout keeps the cart as it was.

**Offer step before cart checkout.** Under **Handoff → Settings → Checkout**, **Show the offer step before cart checkout** controls whether the cart checkout shows upsells first. The offers come from every item in the cart, with duplicates and anything already in the cart removed. Turn it off to go straight from the cart to Stripe. Buy now always follows its own product's upsells.

### Sessions

Set **Product type** to **Session** on the Digital Product field to sell a 1-1 session or meeting. A session has no file. It is bought with Buy now or added to the cart, the same as a download.

- **Delivery is manual.** After payment the buyer gets a confirmation email, and the thanks and order pages show the session title and the **Session note**. If the note is blank, a default line says the buyer will be contacted to arrange the session. The plugin sends no booking link.
- **Scheduling happens outside the plugin.** A CRM-side automation books and follows up. Nothing in Handoff picks a time.
- **Packs are separate products.** A pack of several sessions is its own product with its own price. There is no quantity.
- **Sessions and downloads can be mixed** in the cart, offer step, and checkout. Mixed checkouts combine the download waiver (`consentText`) and session terms (`sessionConsentText`) into one Stripe Checkout acceptance message.
- **Session terms** use the text under **Handoff → Settings → Consent** (`sessionConsentText`), which is a placeholder until it has been reviewed. Each order keeps a snapshot of the text it was sold under. Session terms have no version history yet, so changing them does not create a new version number.

Currency comes from plugin settings (GBP by default). One currency per catalogue. Prices are sent to Stripe as **tax-inclusive** unless you switch tax behaviour to exclusive.

`craft.handoff.price` is the amount Checkout will charge (sale when live, otherwise catalogue). With inclusive tax, that is what UK buyers expect to pay; with exclusive tax, VAT is added on Checkout and the printed number is before VAT.

## Templates

```twig
{{ craft.handoff.buyForm(entry, { label: 'Buy now', class: 'btn' }) }}
{{ craft.handoff.addToCartForm(entry, { label: 'Add to cart', class: 'btn' }) }}

{{ craft.handoff.cartCount() }}           {# items in this browser's cart #}
{{ craft.handoff.isInCart(entry) }}       {# true when the entry is already in the cart #}

{{ craft.handoff.price(entry) }}          {# selling price (sale when live) #}
{{ craft.handoff.compareAtPrice(entry) }} {# catalogue when on sale, else empty #}
{{ craft.handoff.regularPrice(entry) }}   {# always catalogue #}
{{ craft.handoff.isOnSale(entry) }}
{{ craft.handoff.saleStartsAt(entry) }}
{{ craft.handoff.saleEndsAt(entry) }}
{{ craft.handoff.offerPrice(entry) }}     {# Offer price only, empty when not set #}
{{ craft.handoff.upsellPrice(entry) }}    {# price offered as an upsell: Offer price, else regular or sale #}

{% if craft.handoff.isPurchasable(entry) %}
    <p>Ready to buy.</p>
{% endif %}
```

**Sales:** enable **Put on sale**, set a lower sale price, optionally schedule start/end. Stripe keeps a separate sale Price; Checkout picks sale vs catalogue from the live schedule (no re-sync needed when a window opens or closes). Pause with the lightswitch without clearing fields.

`buyForm` renders nothing when the entry is disabled, still syncing, missing a file, or priced at zero. The checkout actions reject those entries as well, and put the reason in the `error` flash. Show it beside the form:

```twig
{% set error = craft.app.session.getFlash('error') %}
{% if error %}<p>{{ error }}</p>{% endif %}
```

Or post your own form (offer-aware start):

```twig
<form method="post">
    {{ csrfInput() }}
    {{ actionInput('handoff-by-roogul/checkout/start') }}
    {{ hiddenInput('entryId', entry.id) }}
    <button>Buy — {{ craft.handoff.price(entry) }}</button>
</form>
```

Fulfilment happens only in the webhook. `/handoff/thanks?session_id=…` never creates an order. If the webhook has not arrived, the page polls for about 30 seconds and then tells the buyer the links are coming by email.

Override these site templates when you want them in your own layout. The routes below use the default storefront path `handoff`. To change it, set **Settings → Checkout → Storefront path** (for example `shop` or `ecom`). That changes every storefront URL. Template names do not change, so overrides keep working. In Twig, use `craft.handoff.url('resend')` (or any other page name) rather than hardcoding `/handoff/…`.

| Template | Route |
|---|---|
| `handoff/offer` | `/handoff/offer` (buy now, and `?cart=1` for cart checkout) |
| `handoff/cart` | `/handoff/cart` |
| `handoff/thanks` (or the path in settings) | `/handoff/thanks` |
| `handoff/order` | `/handoff/orders/{token}` |
| `handoff/download-denied` | failed download |
| `handoff/resend` | `/handoff/resend` |
| `handoff-by-roogul/_emails/delivery` | delivery email |
| `handoff-by-roogul/_emails/resend` | resent links |
| `handoff-by-roogul/_emails/admin-alert` | consent, dispute, webhook failure |

Resend is `POST` `handoff-by-roogul/orders/resend` with an `email` field. The response is always “If we have orders for that address, we've emailed them.” It is limited to 3 requests an hour per IP and per address. A resend rotates the order link, so the previous order URL stops working.

## Downloads

`GET /handoff/download/{token}` streams the file through Craft’s filesystem, so local disks, S3, R2, and Craft Cloud all work. The response sends `Cache-Control: private, no-store`. If the filesystem can make a 60-second pre-signed URL, the buyer is redirected to it instead.

Grants store only SHA-256 hashes. The raw token exists in the email, the URL, and the queue job until that job finishes.

Default limit is 5 downloads and 30 days, snapshotted onto the grant. A full refund or a dispute revokes them. A partial refund keeps them unless **Partial refunds** is set to revoke.

Exclude these paths from Blitz and any CDN cache (replace `handoff` with your storefront path if you changed it):

```
/handoff/cart
/handoff/offer
/handoff/thanks
/handoff/thanks/*
/handoff/orders
/handoff/orders/*
/handoff/download
/handoff/download/*
/handoff/resend
/handoff-by-roogul/webhook
```

## Ad conversions (Meta and Google)

After a paid order is fulfilled, the plugin can send a server-side `Purchase` event to the Meta Conversions API and a `purchase` event to GA4 through the Measurement Protocol. Configure it under **Handoff → Settings → Ads**. Credentials are environment variables, like the Stripe and CRM keys.

**Consent comes first.** Under UK GDPR and PECR, ad measurement needs consent, and sending it from a server does not change that. The plugin therefore sends nothing unless the buyer's consent cookie granted the **marketing** category when checkout started:

- It reads the cookie written by Consent by ROOGUL (name and version are followed automatically when that plugin is installed). Without that plugin it reads a cookie named `consent` in the same JSON format, or whatever you set under Settings → Ads.
- The decision is stored on the order (`adConsent`, plus the time of the buyer's choice), because the webhook that fulfils the order runs later with no browser. Orders from before this feature count as "no consent".
- No consent means no request is made to Meta or Google. The skip is logged against the order.
- A consent version bump in Consent by ROOGUL invalidates old choices here as well.

**What is sent, for consenting buyers only**

| | Meta | GA4 |
| --- | --- | --- |
| Identity | SHA-256 of the email, `fbp`, `fbc`, IP address, user agent | SHA-256 of the email, GA client ID and session ID, IP address (for location) |
| Purchase | Order total, currency, product IDs, order reference | Order total, tax, currency, items, order reference |
| Consent signals | `data_processing_options: []` (Limited Data Use not applied) | `consent.ad_user_data` and `consent.ad_personalization` set to `GRANTED` |

Phone numbers and names are not collected by Checkout, so they are not sent. The raw email address is never sent.

**Browser identifiers** (`fbp`, `fbc`, GA client and session IDs, IP, user agent, the product page URL) are captured at checkout, held in a private table, and deleted as soon as the events have been sent. They are not written to Stripe. Stripe metadata only carries the consent flag and its timestamp. Rows that are never used are purged after seven days.

**Audit trail.** Every attempt is logged per order, with the platform, outcome (`sent`, `retry`, `failed` or `skipped`), HTTP status and a short note. It holds no personal data. It shows on the order page in the control panel. Transient failures retry twice, after 5 and 30 minutes. A permanent failure emails the admin alert recipients once every six hours per platform.

**What you still need on the site**

1. The browser tags, gated by the same consent: the Meta Pixel and Google tag with `data-consent="marketing"` (or Consent Mode in GTM). Without them there are no `_fbp` or `_ga` cookies to capture.
2. A matching browser event on the thanks page, so each platform counts a purchase once. Fire it only when `order` exists, and use the order reference as the shared ID:

```twig
{% if order %}
<script type="text/plain" data-consent="marketing">
  fbq('track', 'Purchase', { value: {{ (order.amountTotal / 100)|json_encode|raw }}, currency: '{{ order.currency }}' }, { eventID: '{{ order.reference }}' });
  gtag('event', 'purchase', { transaction_id: '{{ order.reference }}', value: {{ (order.amountTotal / 100)|json_encode|raw }}, currency: '{{ order.currency }}' });
</script>
{% endif %}
```

   (Adjust the amount for zero-decimal currencies such as JPY.) Meta de-duplicates on `eventID`, and GA4 on `transaction_id`.

3. In GA4, mark `purchase` as a key event. To count it in Google Ads, link the accounts and import that key event.

**Know the limits.** GA4's Measurement Protocol is not Google Ads enhanced conversions. It does not upload to Google Ads, it has no `gclid` field, and Google only reports it was received, not that it was counted. Attribution to an ad click depends on the GA client and session IDs joining the buyer's original session. Buyers who decline are not sent server-side. Google's Consent Mode in the browser still provides modelled conversions for them.

**Privacy policy.** Your policy should name Meta and Google as recipients and say that hashed contact details are shared for ad measurement, and only if the buyer accepted marketing cookies. Suggested wording, for your own review:

> If you accept marketing cookies and then make a purchase, we share a pseudonymised record of that purchase with Meta Platforms and Google so we can measure our advertising. This includes a hashed version of your email address, your IP address, browser details, and the order value. We don't share it if you decline marketing cookies.

## Control panel

**Handoff → Settings → Setup** is the first-run checklist. **Health** is for ongoing webhook and sync diagnostics.

**Handoff → Settings → CRM** syncs paid buyers after fulfilment. Enable Brevo and/or GoHighLevel, point at env vars for API keys, set Brevo list IDs and/or GHL location + tags, and optionally open a GHL opportunity. **Collect marketing consent** adds one unticked checkbox on the buy form / offer step (kept separate from the Stripe cancellation waiver for UK GDPR / PECR). **Only sync buyers who opt in** gates the connectors on that choice. Custom code can listen on `roogul\handoff\services\Crm::EVENT_AFTER_FULFIL`.

**Handoff → Orders** is a read-only element index (All, Paid, Refunded, Needs review) with search and export. The order page shows totals copied from Stripe, the waiver snapshot, marketing opt-in, the download log, and links to the payment in the Dashboard. Editors with **Manage orders** can resend the delivery email, revoke downloads, or reset the download count.

Permissions: `handoff-by-roogul:viewOrders`, `handoff-by-roogul:manageOrders`, `handoff-by-roogul:manageSettings`.

## Tests

```bash
composer test
```

Unit tests cover pricing, download rules, refunds, consent, Checkout parameters, webhook signatures, and Setup readiness. They do not call Stripe. Card payments, tax, and the control panel need a Craft install.

## Not in this version

Free products, bundles, quantities above one, carts that follow the buyer across devices, session booking or calendars, shipping, stock, PDF watermarking, and sales reports. Also not yet: Google Ads API conversion upload (with `gclid` and enhanced conversions), refund adjustments sent to ad platforms, and US state-law Limited Data Use for Meta. The buy-now and cart offer steps and CRM connectors (Brevo / GHL) are available. Phase notes for the rest live in the product spec.
