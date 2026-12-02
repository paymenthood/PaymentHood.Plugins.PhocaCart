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
| Version | 1.1.1 |
| License | GNU General Public License v2 or later |

## Features

- Hosted-page checkout — PCI-friendly redirect flow.
- Multi-provider checkout — offer every provider you connect, in one place.
- One-click connect to a Paymenthood project — no manual API keys.
- Sandbox + Live credentials with a one-toggle switch.
- Server-to-server payment-status confirmation, with a return-page re-check as a fallback.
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

A Paymenthood **project** is one live app and one sandbox app. The shop is connected to exactly one project: the one you choose at the Paymenthood console.

- **Who can connect.** A signed-in Joomla administrator who may edit plugins (the *Access Administration Interface* and *Edit* permissions on Plugins). Nobody else can start, complete or remove a connection, and nothing on the public site can.
- **Before you connect.** Enable the plugin and save it, and open the administrator over **https** (plain http works on `localhost` and `127.0.0.1` only). If your site sits behind a proxy and Joomla sees http, set `$live_site` in `configuration.php` to the https address.
- **Connect.** Click **Connect to Paymenthood**, choose the project at the console and confirm. Finish within 15 minutes, in the same browser where you started; otherwise click Connect again.
- **What you see.** *Connected to project* and the project's name, with the project ID, the live app ID and the sandbox app ID, and a link to each app at the console.
- **Connect to another project.** Runs the same steps and replaces the connection: the shop gets the keys of the project you choose, and a project it was connected to before is no longer used.
- **Disconnect.** Removes the stored project, keys and webhook secrets. The shop takes no Paymenthood payments until you connect it again.
- **Sandbox mode is yours.** Connecting never changes the **Sandbox Mode** switch. A new installation starts in sandbox mode; switch it off and save when you are ready for real payments.
- **Saving the settings keeps the connection.** The keys and secrets are not part of the settings form: they are never in the page, and a Save does not touch them.
- **After updating the plugin.** The shop stays connected: a connection made by an earlier version is carried over as it is, with its keys and webhook tokens, and the Sandbox Mode switch and the order-status IDs stay as you set them. Earlier versions did not store the project's name, so the settings name the project by its ID until you connect again (**Connect to another project**, and choose the same project).

## Configuration

- **Connection** — the Paymenthood project the shop is connected to (see above; no manual API keys).
- **Sandbox / Live** toggle for credential selection.
- **Order-status mapping** — Phoca Cart status IDs for success (default `2`), pending (`1`), failed (`3`) and cancelled (`3`).
- **Log viewer** — shows the plugin log-file path.

## Payment confirmation

After the buyer pays on the Paymenthood hosted page, the plugin re-checks the
authoritative payment state with Paymenthood before it updates the Phoca Cart order,
so an order is only marked paid once Paymenthood confirms it server-side. A re-check on
the buyer's return page acts as a fallback.

## What the plugin checks

- **Webhooks.** A webhook is acted on only with the app's webhook token and a valid Standard Webhooks signature (`webhook-id`, `webhook-timestamp`, `webhook-signature`), made with the signing secret of the same app (sandbox or live, as **Sandbox Mode** says) within 5 minutes of the shop's clock. Otherwise the plugin answers 401, touches no order, and the log says why: `missing`, `malformed`, `outside_window` (with the clocks' difference) or `mismatch`.
- **A new signing secret.** After you rotate an app's signing secret at the Paymenthood console, its webhooks are refused until you connect again (**Connect to another project**, and choose the same project). A shop connected by an earlier version has no signing secret: its webhooks are checked by the token alone, the log says so on each one, and connecting again the same way fetches the secret.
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
