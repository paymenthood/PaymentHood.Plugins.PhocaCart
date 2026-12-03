# Paymenthood — Phoca Cart Payment Plugin

A Phoca Cart payment plugin that integrates **Paymenthood** checkout with
**Phoca Cart on Joomla 4 / 5**. Shoppers pay with any provider you connect in your
Paymenthood dashboard, and you switch providers without changing your store.

| Item | Value |
| --- | --- |
| Joomla | 4.x / 5.x |
| Phoca Cart | 4.x+ |
| PHP | 8.1+ |
| Plugin | `plg_pcp_paymenthood` (group `pcp`) |
| Namespace | `Joomla\Plugin\PhocacartPayment\Paymenthood` |
| Version | 1.2.1 |
| License | GNU General Public License v2 or later |

## Features

- Hosted-page checkout — PCI-friendly redirect flow.
- Multi-provider checkout — offer every provider you connect, in one place.
- One-click connect to a Paymenthood project — no manual API keys.
- Sandbox + Live credentials with a one-toggle switch.
- PaymentHood's merchant API v2: payments made once per order, signed events, and a return-page re-check as a fallback.
- Configurable Phoca Cart order-status IDs for success / pending / failed / cancelled.
- Supported-providers grid and inline log viewer in the plugin settings.

## Installation

1. Install the plugin zip via **System → Install → Extensions** in Joomla.
2. Enable it at **System → Plugins → "plg_pcp_paymenthood"** (group `pcp`).
3. Open the plugin settings and click **Connect to Paymenthood**. Sign in at the Paymenthood console, choose the project to connect (or create your first one) and confirm. You are sent back to the plugin settings, which now show the connected project — the keys of its sandbox and live apps are stored automatically.
4. In Phoca Cart, enable Paymenthood as a payment method and, optionally, set the order-status IDs.

📖 Full step-by-step guide:
<https://www.paymenthood.com/integrations/phoca-cart/>

## Connecting the shop to a project

A Paymenthood **project** is one live app and one sandbox app. The shop is connected to exactly one project: the one you choose at the Paymenthood console, and to a shop in each of its two apps, whose keys (`ph_live_…`, `ph_sandbox_…`) the plugin calls PaymentHood's merchant API v2 with.

- **Who can connect.** A signed-in Joomla administrator who may edit plugins (the *Access Administration Interface* and *Edit* permissions on Plugins). Nobody else can start, complete or remove a connection, and nothing on the public site can.
- **Before you connect.** Enable the plugin and save it, and open the administrator over **https**, at the site's public address (plain http connects on `localhost` and `127.0.0.1` only, and such a site's checkout does not offer Paymenthood: PaymentHood registers an events address over https alone). If your site sits behind a proxy and Joomla sees http, set `$live_site` in `configuration.php` to the https address.
- **Connect.** Click **Connect to Paymenthood**, choose the project at the console and confirm. Finish within 15 minutes, in the same browser where you started; otherwise click Connect again.
- **The site's own address.** The connect stores the site's address as the administrator's request that started it gives it. Every address the plugin gives PaymentHood or a buyer (the events address, the buyer's return address, the pay link) starts with Joomla's `$live_site` where it is set and https, else with that stored address: never with the host a later request names. A shop with neither (its connection made before the connect stored one, and no https `$live_site`) takes no payment, and its log says to connect again. **Changing the site's address needs a reconnect** (**Connect to another project**, and choose the same project, from the new address): until then, PaymentHood posts events to the old one and buyers return there.
- **Events.** The connect also tells each app's shop where to post its events: the site's own address, then `index.php?option=com_phocacart&view=response&task=response.paymentwebhook&type=paymenthood`, with a webhook token of the shop's own (`PUT /api/apps/{appId}/shops/{shopId}/event-subscription` on the console API). The address has no `pid`: Phoca Cart's webhook task (checked against its source, `site/controllers/response.php`) reads it as 0 when absent and only passes it on. PaymentHood posts events over https only. An app whose shop could not be told its events address is not offered at checkout until it is: the connect says so as an error, with no word of success, and the app's card in the settings says *Its events are not registered: connect again*. Make the site reachable over https, then press **Connect to another project** and choose the same project.
- **What you see.** *Connected to project* and the project's name, with the project ID, the live app ID and the sandbox app ID, and a link to each app's gateways at the console: **Manage Gateways** where the app has a gateway, **Complete Setup** where it has none yet. A live app whose project is unpaid or closed shows **Renew PaymentHood Project**, which opens the app's billing at the console.
- **Connect to another project.** Runs the same steps and replaces the connection: the shop gets the keys of the project you choose, and a project it was connected to before is no longer used.
- **Disconnect.** First asks each app's shop, with its own key, to post its events no more (a `PUT` of the subscription with no `url`; best effort), then removes the stored project, shops, keys and webhook secrets. The shop takes no Paymenthood payments until you connect it again.
- **Sandbox mode is yours.** Connecting never changes the **Sandbox Mode** switch. A new installation starts in sandbox mode; switch it off and save when you are ready for real payments.
- **Saving the settings keeps the connection.** The keys and secrets are not part of the settings form: they are never in the page, and a Save does not touch them.
- **After updating from 1.1.0 or earlier.** Those versions connected with keys of PaymentHood's merchant API v1, which this version does not use (1.0.0 kept them in the plugin's settings, 1.1.0 beside them): the shop counts as not connected, its checkout does not offer Paymenthood, and the settings show **Reconnect to PaymentHood**. Press it and choose the same project; a connect or a disconnect takes 1.0.0's keys out of the settings. The Sandbox Mode switch and the order-status IDs stay as you set them.

## Configuration

- **Connection** — the Paymenthood project the shop is connected to (see above; no manual API keys).
- **Sandbox / Live** toggle for credential selection.
- **Order-status mapping** — Phoca Cart status IDs for success (default `2`), pending (`1`), failed (`3`) and cancelled (`3`). Pending and success set to the same status is not supported: an order would count as awaiting its payment and as paid at once.
- **Log viewer** — shows the plugin log-file path.

## Payment confirmation

The plugin calls PaymentHood's merchant API v2 (`https://merchant-api.paymenthood.com/v2/apps/{appId}/…`) with the key of the app that **Sandbox Mode** names:

- **Continue to pay** looks at the order first: a paid order goes to its result page, a failed or cancelled one back to the checkout. An order whose payment is of the other app (Sandbox Mode switched since) is not paid in this one: its buyer goes back to the checkout only where that payment, read from its app, has ended; else to the order's result page, or, where it cannot be read, to the page that asks them to try again. An order whose total or currency is missing, zero or cannot be used, or whose ID is longer than 9 digits (a payment's reference names one of 9 at most), is not paid here. Then it makes the order's payment, `POST …/payments`, once per order: its reference is the order's ID, so a second click is answered the same payment, and a payment of the reference made with other input is read by its reference. A guest is the customer `guest-{order ID}`; a signed-in buyer, their Joomla user ID. Whatever the answer, its status comes first: a payment captured, or authorized (received, awaiting its confirmation), sends the buyer to the result page whatever its amount, as it may be the order's own, and is noted on the order only where it was made for the order's total in its currency. Any other payment is taken only as the order's own: its reference, the order's amount and currency, and a status this version knows. One of another amount or currency is not paid for the order, nor noted on it; an answer that is empty, unreadable, of an unknown status or without a readable amount tells nothing, and the buyer is asked to try again. The payment is then noted on the order with the order's row locked, after the order is checked again there: only an order of this plugin's method, with no other payment noted, that still awaits its payment, its total and currency the payment's, is noted and gets a session; one paid or cancelled meanwhile goes to its result page, one edited since back to the checkout; where the note cannot be written, the buyer is asked to try again. The buyer is then sent to a checkout session of it, `POST …/payments/{paymentId}/checkout-sessions`. A payment that has ended (failed, canceled or expired) is not paid again, and the buyer is asked to confirm the order again. An app whose project is unpaid or closed (`appInactive`, wherever PaymentHood says so), or none of whose gateways takes the order's currency (`invalidPaymentProfile`), shows the buyer that the payment service is unavailable. Where no certain answer came (a timeout, a failed lookup or session request), the buyer is asked to try again, for the same order: never told it expired.
- **One payment per order.** The order notes its payment when it is made or first taken: its ID and app, and its page at the console (`params_payment`: `ph_payment_id`, `ph_app_id`, `ph_detail_url`), the revision of the payment's last read processed for the order (`ph_revision`), what the order's history last said of a payment that keeps it at its status, or of a reversal (`ph_noted`, so it is said once), and that the plugin confirmed the order for the payment (`ph_paid`, so it is confirmed once), written after its history entry onto `params_payment` as read again right then; its history names the payment's ID as the transaction ID. That note is never overwritten: an event or a return for another payment changes nothing, and neither does one for an order of another payment method. An order with no payment noted (its payment not made by this version's pay action) is taken only by a capture made for it, its reference, amount and currency the order's, which is then noted; no other payment, failed, canceled, expired, refunded or disputed, ever changes it.
- **The payment page** shows the gateways that take the order's currency, as `GET …/payment-profiles?currency=` lists them, each with its icon from the console's list (its name where that has none, or fails), and no pay button, but the notice that the payment service is unavailable, where none does, where the list cannot be read, where the app is inactive, or where the order's total or currency cannot be used. The checkout's list of payment methods shows the icons of those gateways alone, for the currency of the visitor's cart.
- **Events.** For each change of a payment, PaymentHood posts an event to the shop; the plugin reads the payment back, `GET …/payments/{paymentId}`, with a short wait (10 seconds) and before the order is locked, checks that it is the payment the event named, with a status and a revision, and updates the Phoca Cart order whose ID is the payment's reference. With the order's row locked, the read's revision is compared with the one the order notes: only a newer one is processed, and every read processed notes its revision, whether it changes the order or not, so an older read never wins and a stale capture never confirms an order a refund or a failure settled since. The very revision processed last is taken again for one thing alone: to say what holds the order, or a refund in whole or a lost dispute, where its history has not said it yet (a revision 1.2.0 processed with no such line); it never changes a status. No call to PaymentHood is made with the row locked. The sandbox app's events act only while the store is in sandbox mode; the live app's always.
- **The result page.** A re-check on the buyer's return acts as a fallback: the payment noted on the order, read by its ID, or `GET …/payments?referenceId={order ID}`, applied as an event would be. A lookup that is not certain (it fails, finds nothing, or reads a status this version does not know) acts on nothing. The card shows what the decision made with the order's row locked left: paid, failed or cancelled as the order is, and the payment's own state only where the payment was taken as the order's and the order agrees with it (received for an authorized payment of an order that awaits it, refunded for a refund in whole; an order cancelled by hand whose payment has a part refunded or an open dispute shows cancelled, though failed and cancelled share one status); **Continue Payment** only for a payment still open, of an order that awaits it, in the app the store takes payments in now. It shows the amount charged and its currency (the payment's, else the order's total in its own currency), never the amount in the shop's base currency, and the Sandbox badge where the payment was read from the sandbox app.
- **Order statuses.** A captured payment ready for fulfilment sets the success status, but only where its captured amount, in the order's currency, is at least the order's total (a capture whose amount is not told sets nothing), and once: an order the plugin confirmed for its payment is never confirmed again, though a person put it back to pending, so its notifications, stock and invoice run once; a payment refunded in whole (its refund at least the captured amount, in its currency) or whose dispute is lost, the cancelled status, an order that awaits its payment too, which is never paid for a payment whose money went back; a canceled payment the cancelled status; a failed or expired payment the failed status; one not paid yet the pending status. A part refunded (an amount above zero, below the captured amount, in its currency) or an open dispute changes no status, whatever the order's status: an order that awaits its payment stays at its pending status for you to settle, and a paid or shipped one stays as it is. Nor does a captured payment held for review, with a refund on its way or an outcome not known yet, or with a refund that cannot be weighed against its capture, or an authorized payment held for review, until it is settled; nor a status this version does not know. A payment that keeps an order at its status this way writes a line in the order's history saying what it tells, once for what it tells: what was captured and refunded, the dispute and its reason, and why it is held; it is said again only where a fact changed (`ph_noted`), and once nothing holds the order, a later hold is said again. A refund in whole or a lost dispute of an order cancelled already, or failed, changes no status either, and is said in its history the same way, once; and one the plugin applied never cancels the order again, though you reopen it. The line of a status change names what was captured and refunded, and the dispute, too. An order whose total or currency is missing, zero or cannot be used is never settled (logged); its total is its brutto row, where it has one, even of zero, and is made up from its other rows only where it has none.
- **A settled order is never moved back.** A payment moves only an order that awaits its payment, at the pending status or at the one Phoca Cart gives a new order; a refund in whole or a lost dispute also a paid one, at the success status or at any status the shop moved it to since (every status that neither awaits its payment nor is the failed or the cancelled one, *Shipped* say). The whole change (the status, Phoca Cart's notifications, stock and invoice, the history and the note of the payment) is one transaction with the order's row locked (`SELECT … FOR UPDATE`), so two deliveries change an order once; a failure takes all of it back and answers 500, and PaymentHood's next delivery makes the whole change.

## What the plugin checks

- **Events.** An event is acted on only with the webhook token of one of the shop's two apps, then a valid Standard Webhooks signature (`webhook-id`, `webhook-timestamp`, `webhook-signature`) made with the signing secret of that app's shop within 5 minutes of the shop's clock, and it must name that app as its `source`. The app is the event's own, whatever **Sandbox Mode** says now, so switching the mode strands no payment. Otherwise the plugin answers 401 (or 400 for an event of another app), touches no order, and the log says why: `invalid token`, or the signature's `missing`, `malformed`, `outside_window` (with the clocks' difference) or `mismatch`. A `test` event, or one of a type this version does not handle, is answered 200 and changes nothing; one without a type, 400. An event whose payment cannot be read now, or is read without a status or a revision, is answered 502 (503 for an inactive app), and one the shop cannot take now (its stored connection unreadable, a failed change) 500: PaymentHood sends it again, a live shop's for 10 days, after which it shows as failed in PaymentHood's console, whose **Send all now** sends all of the shop's failed events again, and its waiting ones at once. One the shop will never act on is answered 200 and logged as skipped: a payment not the shop's, or whose reference names no order of the shop, an order that does not exist, is of another payment method or has another payment noted.
- **A new signing secret.** After you rotate a shop's signing secret at the Paymenthood console, its events are refused until you connect again (**Connect to another project**, and choose the same project), which fetches the new one.
- **The log.** It never holds a key, a token, a secret, an order's proof, a payer's link or a buyer's own data, nor any value a request names (the return's payment ID, the host it names): a refusal of PaymentHood's is logged with every secret the plugin holds cut out, and an icon's address without its query.
- **The buyer's pages.** The pay link and the result page name the order in their address, so a long payment still ends on its result page after the session has expired. The address also carries a proof made from the order's own token and the site's secret (`$secret` in `configuration.php`). Without it, or with another order's, the plugin pays for, shows, changes and remembers nothing, and the visitor sees *This payment link is not valid. Please return to the shop.* (HTTP 403). Links made by an earlier version, or before the site's secret changed, are refused; the webhook still settles their orders.

## Development

The plugin's own checks run with plain PHP, with no Joomla:

```
php tests/webhook-order-check.php
php tests/connect-check.php
php tests/asset-version-check.php
php tests/manifest-check.php
php tests/admin-theme-check.php
```

Every stylesheet, script and image the plugin serves gets its address from `AssetVersion::url()`, which adds the file's version (`?v=`, its time, which an install or an update writes anew), so a shop's caches and its visitors' browsers take the new files with the update. `tests/asset-version-check.php` fails when an address is written by hand.

The admin cards (the connection, the providers and the order's PaymentHood card) are dark exactly where the Joomla admin is: under `[data-bs-theme="dark"]`, which Joomla 5.1 and later put on `<html>`, and under `[data-ph-dark]`, which `AdminTheme`'s script puts there on Joomla 5.0, whose dark admin follows the system and says nothing on the page. Joomla 4 has no dark admin. `tests/admin-theme-check.php` fails when a card follows the system's dark mode itself, misses Joomla 5.0, or loads the styles without the script.

## Releasing

A release raises `<version>` in `paymenthood.xml` and the table above, tags the commit `v<version>` and attaches the plugin's zip, `paymenthood-phocacart.zip`, to its GitHub release; the zip is the tagged files without `tests/`:

```
git archive --format=zip -o paymenthood-phocacart.zip v<version> -- . ':(exclude).git*' ':(exclude)tests'
```

Joomla learns of the release from the update server the manifest names, <https://www.paymenthood.com/updates/joomla/plg_pcp_paymenthood.xml>. The website builds it from `_data/integrations/phoca-cart.yml`: the release raises `software.version` there and puts the zip's SHA-256 in `joomla_update.sha256`, which Joomla checks before it installs the update. `php tests/manifest-check.php` fails when the manifest names another update server, or when the README's table and the manifest differ.

## Version history

- **1.2.1** (2026-12-03) — An order whose payment PaymentHood already shows as captured and then refunded, disputed or held (as the first news of a payment can) is never paid. Refunded in full, or its dispute lost, it is cancelled, as before, a paid order too, and its history now names what was captured and refunded, and the dispute. A part refunded or an open dispute no longer cancels an order, whatever its status: one that still awaits its payment stays pending for you to settle, and a paid or shipped one stays as it is (where 1.2.0 cancelled it and put its stock back), with a note in its history of what was captured, refunded or disputed, and the dispute's reason. A review hold (of an authorized payment too), a refund on its way or an outcome not known yet is noted too, and so is a refund in whole or a lost dispute of an order cancelled already or failed, which keeps its status. Each note is written once for what it tells, again only where a fact changed or a hold came back after it ended, and a hold 1.2.0 had read without a note is noted at its next read. An order is confirmed for its payment once: one you put back to pending is not confirmed again (no second notification or stock change). The result page shows an order cancelled by hand whose payment has a part refunded as cancelled, never as refunded.
- **1.2.0** (2026-12-02) — The plugin calls PaymentHood's merchant API v2 alone. A connect asks for v2 keys, stores each app's shop and registers the shop's events address with its webhook token. A payment is made once per order and paid through a checkout session; events are CloudEvents, taken with the webhook token and the Standard Webhooks signature of the app they name; the return page reads the order's payment by its reference. The settings' links open the console's gateways and billing pages, and an order notes its one payment, with its app and page at the console. A payment settles only an order that awaits it, for its whole total, in one transaction with the order's row locked; the payment is read before the lock, an older read never wins (every read processed notes its revision), and a settled order is never moved back, while a refund or a dispute moves a paid order at whatever status the shop gave it since. An order with no payment noted is taken only by a capture made for it. An event the shop will never act on is answered 200. A payment of another amount or currency, or of a status this version does not know, is never noted on its order. Every address given to PaymentHood or a buyer starts with the site's own (an https `$live_site`, else the one the connect stored), and an app whose events address could not be registered is not offered at checkout until a reconnect. Every call to PaymentHood waits 10 seconds at most to connect and 30 in all. A shop connected by 1.1.0 or earlier is asked to reconnect. The connect names the store's currency, so a new project's sandbox app gets a Test gateway in it and takes a sandbox payment at once. The setup cards say "No gateway takes EUR" where none takes the shop's currency, and the payment page says the store takes no payment in it, where it said "temporarily unavailable".
- **1.1.0** (2026-12-01) — The project connect, the order's proof on the buyer's pages, signed webhooks, PaymentHood's production addresses and versioned asset addresses.
- **1.0.0** — First release.

## Support

- **Email:** support@paymenthood.com
- **Installation guide:** <https://www.paymenthood.com/integrations/phoca-cart/installation/>
- **Developers:** <https://www.paymenthood.com/developer/>

## License

GNU General Public License v2 or later.

## About PaymentHood

[PaymentHood](https://www.paymenthood.com) is a payment orchestration platform that connects your store to 40+ payment providers through a single free, open-source plugin — with automatic routing, failover, webhook verification and server-side confirmation handled for you. Add or switch providers from a dashboard without touching code.

- 🔌 **One integration, 40+ providers** — PayPal, Stripe, Adyen, Paystack, Razorpay, Binance Pay and more
- 🆓 **Free & open-source** — no per-transaction fee from PaymentHood; you pay only your provider's processing fees
- 🔁 **Automatic routing & failover** between providers
- 🛡️ **Signed webhooks + server-side verification** built in

**Links:** [Website](https://www.paymenthood.com) · [Phoca Cart integration](https://www.paymenthood.com/integrations/phoca-cart/) · [Developers](https://www.paymenthood.com/developer/) · [All integrations](https://www.paymenthood.com/integrations/) · [Create a free account](https://www.paymenthood.com/pricing/)
