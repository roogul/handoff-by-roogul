# Handoff by ROOGUL

Sell ebooks and digital downloads with Stripe Checkout.

This is a Craft 5 plugin for sites that sell a few downloadable products. It is not a replacement for a full commerce system: there is no cart, no shipping, no stock, and no customer accounts. Stripe is the source of truth for money, tax, receipts, promotion codes, and refunds. Craft owns the catalogue and decides who can download which file.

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
3. Add a **Digital Product** field to an entry type. Set a catalogue price above zero and at least one file from the private volume. Optional **sale** (price, enable switch, start/end) sits on the field; tax code, download limits, **offer price**, and **offer upsells** live under Advanced.
4. Save the entry. Sync runs in the queue, so a Stripe outage does not block the save. The field shows the Stripe product id, any error, and a link to the Dashboard.

### Offer upsells

Buy now can open a one-shot **offer step** (`/handoff/offer`) before Stripe Checkout:

1. On an add-on product, set an **Offer price** lower than its catalogue price and save so Stripe syncs a second Price.
2. On the primary product, choose that add-on under **Offer upsells**.
3. `craft.handoff.buyForm` posts to `handoff-by-roogul/checkout/start`. If the primary has valid upsells, the buyer lands on the offer page; otherwise Checkout starts immediately.
4. Selected upsells use their offer Stripe Price. The primary always uses the catalogue Price. Server-side allowlisting ignores anything not configured on the primary.

There is no persistent cart. Quantity is always one per product.

Currency comes from plugin settings (GBP by default). One currency per catalogue. Prices are sent to Stripe as **tax-inclusive** unless you switch tax behaviour to exclusive.

`craft.handoff.price` is the amount Checkout will charge (sale when live, otherwise catalogue). With inclusive tax, that is what UK buyers expect to pay; with exclusive tax, VAT is added on Checkout and the printed number is before VAT.

## Templates

```twig
{{ craft.handoff.buyForm(entry, { label: 'Buy now', class: 'btn' }) }}

{{ craft.handoff.price(entry) }}          {# selling price (sale when live) #}
{{ craft.handoff.compareAtPrice(entry) }} {# catalogue when on sale, else empty #}
{{ craft.handoff.regularPrice(entry) }}   {# always catalogue #}
{{ craft.handoff.isOnSale(entry) }}
{{ craft.handoff.saleStartsAt(entry) }}
{{ craft.handoff.saleEndsAt(entry) }}
{{ craft.handoff.offerPrice(entry) }}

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

Override these site templates when you want them in your own layout:

| Template | Route |
|---|---|
| `handoff/offer` | `/handoff/offer` |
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

Exclude these paths from Blitz and any CDN cache:

```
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

Free products, bundles, a persistent multi-item cart, PDF watermarking, and sales reports. The one-shot offer step and CRM connectors (Brevo / GHL) are available; a lasting cart is not. Phase notes for the rest live in the product spec.
