# Paymenthood — Complete Integration Guide

> **Purpose:** Everything required to integrate Paymenthood into any platform or framework. All API endpoints, HTML/CSS/JS, logo assets, OAuth flow, webhook handling, and admin/frontend separation are documented here independently of any specific shopping extension.

---

## Table of Contents

1. [Architecture Overview](#1-architecture-overview)
2. [Service URLs (Single Source of Truth)](#2-service-urls-single-source-of-truth)
3. [Logo Assets](#3-logo-assets)
4. [OAuth Flow — Connecting a Merchant Account](#4-oauth-flow--connecting-a-merchant-account)
   - 4.1 [Step 1 — Redirect merchant to Paymenthood Panel](#41-step-1--redirect-merchant-to-paymenthood-panel)
   - 4.2 [Step 2 — Paymenthood redirects back with licenseId + authorizationCode](#42-step-2--paymenthood-redirects-back-with-licenseid--authorizationcode)
   - 4.3 [Step 3 — Exchange authorizationCode for app credentials](#43-step-3--exchange-authorizationcode-for-app-credentials)
   - 4.4 [Step 4 — Persist credentials](#44-step-4--persist-credentials)
   - 4.5 [Step 5 — Register webhook auth secret](#45-step-5--register-webhook-auth-secret)
5. [Credential Storage Schema](#5-credential-storage-schema)
6. [API Reference — All cURL Examples](#6-api-reference--all-curl-examples)
   - 6.1 [GET /api/licenses/{licenseId}](#61-get-apilicenseslicenseid)
   - 6.2 [GET /api/apps/{appId}](#62-get-apiappsappid)
   - 6.3 [PATCH /api/apps/{appId} — Register Webhook Auth](#63-patch-apiappsappid--register-webhook-auth)
   - 6.4 [GET /api/apps/{appId}/payment-profiles/payment-checkout-methods](#64-get-apiappsappidpayment-profilespayment-checkout-methods)
   - 6.5 [GET /api/apps/providers](#65-get-apiappsproviders)
   - 6.6 [POST /api/apps/{appId}/payments/hosted-page](#66-post-apiv1appsappidpaymentshosted-page)
   - 6.7 [GET /api/apps/{appId}/payments/referenceId:{orderId}](#67-get-apiappsappidpaymentsreferenceidorderid)
7. [Admin Area — Settings UI](#7-admin-area--settings-ui)
   - 7.1 [Fields Required](#71-fields-required)
   - 7.2 [OAuth Connect Card HTML](#72-oauth-connect-card-html)
   - 7.3 [Gateway Status Cards HTML (Sandbox + Live)](#73-gateway-status-cards-html-sandbox--live)
   - 7.4 [Supported Providers Grid HTML](#74-supported-providers-grid-html)
   - 7.5 [Admin CSS — setupbutton.css](#75-admin-css--setupbuttoncss)
   - 7.6 [Admin CSS — providers.css](#76-admin-css--providerscss)
   - 7.7 [Admin JS — setupbutton.js](#77-admin-js--setupbuttonjs)
8. [Frontend (Client Area) — Checkout Flow](#8-frontend-client-area--checkout-flow)
   - 8.1 [Step 1 — Signal platform to proceed to payment](#81-step-1--signal-platform-to-proceed-to-payment)
   - 8.2 [Step 2 — Create hosted payment session](#82-step-2--create-hosted-payment-session)
   - 8.3 [Step 3 — Render the Payment Card](#83-step-3--render-the-payment-card)
   - 8.4 [Payment Card HTML Structure](#84-payment-card-html-structure)
   - 8.5 [Payment Card Inline CSS](#85-payment-card-inline-css)
   - 8.6 [Provider Icon Strip (Checkout Payment List)](#86-provider-icon-strip-checkout-payment-list)
   - 8.7 [Localhost Warning Banner](#87-localhost-warning-banner)
   - 8.8 [Sandbox Badge](#88-sandbox-badge)
   - 8.9 [Service Unavailable State (Empty Checkout Methods)](#89-service-unavailable-state-empty-checkout-methods)
9. [Callback URLs & Webhook Handling](#9-callback-urls--webhook-handling)
   - 9.1 [Return URL](#91-return-url)
   - 9.2 [Cancel URL](#92-cancel-url)
   - 9.3 [Webhook / IPN](#93-webhook--ipn)
   - 9.4 [Webhook Payload Schema](#94-webhook-payload-schema)
   - 9.5 [Order Status Mapping](#95-order-status-mapping)
10. [Payment Result / Confirmation Card](#10-payment-result--confirmation-card)
    - 10.1 [Result Card States](#101-result-card-states)
    - 10.2 [Result Card HTML Structure](#102-result-card-html-structure)
    - 10.3 [Result Card CSS](#103-result-card-css)
    - 10.4 [Service Unavailable Card (AppInactiveException)](#104-service-unavailable-card-appinactiveexception)
11. [Error Handling — API Exceptions](#11-error-handling--api-exceptions)
    - 11.1 [AppInactiveException (HTTP 400)](#111-appinactiveexception-http-400)
    - 11.2 [Payment Already Used (HTTP 400)](#112-payment-already-used-http-400)
    - 11.3 [Empty Checkout Methods](#113-empty-checkout-methods)
12. [Amount Calculation](#12-amount-calculation)
13. [Hosted Payment Request — Full Payload Reference](#13-hosted-payment-request--full-payload-reference)
14. [Provider Icon Handling](#14-provider-icon-handling)
15. [HMAC Signature Utility](#15-hmac-signature-utility)
16. [Security Checklist](#16-security-checklist)
17. [Admin Area vs. Frontend — Separation of Concerns](#17-admin-area-vs-frontend--separation-of-concerns)
18. [Language Strings Reference](#18-language-strings-reference)
19. [Integration Checklist for Any Platform](#19-integration-checklist-for-any-platform)

---

## 1. Architecture Overview

```
┌──────────────────────────────────────────────────────────────┐
│  ADMIN AREA  (Back-end, authenticated merchant only)         │
│                                                              │
│  Plugin / Module Settings Page                               │
│  ┌───────────────────────────────────────────────────────┐   │
│  │  OAuth "Connect" card   — merchant connects account   │   │
│  │  Gateway status cards   — Sandbox / Live app state    │   │
│  │  Providers overview     — all available provider logos│   │
│  │  Log viewer             — debug log file path         │   │
│  └───────────────────────────────────────────────────────┘   │
│           │ merchant clicks "Connect to Paymenthood"         │
│           ▼                                                   │
│  Redirect → Paymenthood Panel  (external)                    │
│           │ returns licenseId + authorizationCode            │
│           ▼                                                   │
│  Your callback endpoint → call license API                   │
│  Parse sandbox / live credentials → save to storage          │
│  Register webhook Bearer secret with Paymenthood             │
└──────────────────────────────────────────────────────────────┘

┌──────────────────────────────────────────────────────────────┐
│  FRONTEND  (Public, buyer-facing)                            │
│                                                              │
│  Checkout / payment selection page                           │
│  ┌───────────────────────────────────────────────────────┐   │
│  │  Inject JS → fetch checkout methods via AJAX          │   │
│  │  Render small provider icon strip next to option      │   │
│  └───────────────────────────────────────────────────────┘   │
│           │ buyer confirms order                              │
│           ▼                                                   │
│  Your platform signals: proceed to payment                   │
│  POST /api/apps/{appId}/payments/hosted-page              │
│           │ receive redirectUrl                               │
│           ▼                                                   │
│  Render payment card HTML  (logo, provider tiles, CTA)       │
│           │ buyer clicks "Continue to pay"                    │
│           ▼                                                   │
│  Paymenthood Hosted Payment Page  (external)                 │
│           │                                                   │
│           ├──── returnUrl  → your return handler             │
│           ├──── webhookUrl → your IPN / webhook endpoint     │
│           └──── (cancel)   → your cancel handler             │
└──────────────────────────────────────────────────────────────┘
```

---

## 2. Service URLs (Single Source of Truth)

Define these once in your integration and reference them everywhere:

```php
// PHP constants example
const PANEL_URL           = 'https://black-cliff-07cabf01e.7.azurestaticapps.net';
const PAYMENT_APP_API_URL = 'https://payment-app-service-stage-eje7arhbe0crhpcu.westeurope-01.azurewebsites.net';
const PAYMENT_API_URL     = 'https://payment-service-stage-baauhwa0ghbjdzc7.westeurope-01.azurewebsites.net';
```

| Constant               | URL                                                                                  | Purpose                                              |
|------------------------|--------------------------------------------------------------------------------------|------------------------------------------------------|
| `PANEL_URL`            | `https://black-cliff-07cabf01e.7.azurestaticapps.net`                               | Merchant sign-in, OAuth redirect, app deep-links     |
| `PAYMENT_APP_API_URL`  | `https://payment-app-service-stage-eje7arhbe0crhpcu.westeurope-01.azurewebsites.net` | License API, app management, providers, checkout methods |
| `PAYMENT_API_URL`      | `https://payment-service-stage-baauhwa0ghbjdzc7.westeurope-01.azurewebsites.net`     | Create hosted payment sessions                       |

> These are **stage / pre-production** URLs. Swap in production URLs when going live.

---

## 3. Logo Assets

> **Logo filenames:**
> - `paymenthood-logo-dark.png` — dark version (white/light logo, for dark backgrounds)
> - `paymenthood-logo-light.png` — light version (dark logo, for light/white backgrounds)

Two PNG files are needed. Host them wherever your platform serves static plugin assets.

| File | Purpose |
|------|---------|
| `paymenthood-logo-dark.png` | Used on **dark backgrounds** — checkout card header, DB image field |
| `paymenthood-logo-light.png` | Used on **light backgrounds** — admin settings card header |

### Logo URL construction

```php
$baseUrl   = 'https://your-store.com/path/to/paymenthood/images/logos/';
$logoLight = $baseUrl . 'paymenthood-logo-light.png';
$logoDark  = $baseUrl . 'paymenthood-logo-dark.png';
```

### Admin — dual light/dark logo (CSS-controlled)

Place both `<img>` tags in the header and let CSS switch them:

```html
<div class="ph-logo-wrap">
    <img src="{logoLight}" class="ph-logo ph-logo-light" alt="Paymenthood">
    <img src="{logoDark}"  class="ph-logo ph-logo-dark"  alt="Paymenthood">
</div>
```

```css
/* Default: light mode */
.ph-logo-dark  { display: none; }
.ph-logo-light { display: block; }

/* OS dark mode */
@media (prefers-color-scheme: dark) {
    .ph-logo-light { display: none !important; }
    .ph-logo-dark  { display: block !important; }
}

/* Bootstrap 5 / explicit dark class */
[data-bs-theme="dark"] .ph-logo-light,
.dark-theme .ph-logo-light { display: none !important; }

[data-bs-theme="dark"] .ph-logo-dark,
.dark-theme .ph-logo-dark  { display: block !important; }
```

### Frontend payment card — embed logo as base64

To avoid an extra HTTP request and CORS issues on the checkout page, read the file server-side and embed it:

```php
$logoPng = '/absolute/path/to/paymenthood-logo-dark.png';
$logoSrc = file_exists($logoPng)
    ? 'data:image/png;base64,' . base64_encode(file_get_contents($logoPng))
    : 'https://your-store.com/path/to/paymenthood-logo-dark.png';
```

```html
<img src="{$logoSrc}" alt="Paymenthood"
     style="display:block;height:56px;min-height:56px;max-height:56px;width:auto;max-width:none;flex:0 0 auto;">
```

---

## 4. OAuth Flow — Connecting a Merchant Account

### 4.1 Step 1 — Redirect merchant to Paymenthood Panel

When the merchant clicks **Connect to Paymenthood** in your admin settings, redirect them to:

```
GET {PANEL_URL}/auth/signin
    ?returnUrl={URL-encoded callback URL in your admin}
    &grantAuthorization=true
```

**Full example:**
```
https://black-cliff-07cabf01e.7.azurestaticapps.net/auth/signin
  ?returnUrl=https%3A%2F%2Fyour-store.com%2Fadmin%2Fplugins%2Fedit%3Fid%3D42
  &grantAuthorization=true
```

The `returnUrl` must point back to your admin settings page for the payment plugin. Paymenthood will append `licenseId` and `authorizationCode` to it after sign-in.

---

### 4.2 Step 2 — Paymenthood redirects back with licenseId + authorizationCode

After authorisation, Paymenthood appends these params to your `returnUrl`:

```
https://your-store.com/admin/plugins/edit?id=42
    &licenseId={uuid}
    &authorizationCode={short-lived-jwt}
```

Detect these GET params when your settings page loads. If both are present, proceed to step 3.

**Guard against re-activation:** Before calling the API, check whether the same `licenseId` already has credentials saved. If yes, skip the API call.

---

### 4.3 Step 3 — Exchange authorizationCode for app credentials

```
GET {PAYMENT_APP_API_URL}/api/licenses/{licenseId}
Authorization: Bearer {authorizationCode}
Accept: text/plain
```

**Response — JSON array of license objects:**
```json
[
  {
    "licenseId": "uuid-of-license",
    "isSandbox": true,
    "appId": "sandbox-app-id-uuid",
    "authorizationCode": "sandbox-bearer-token"
  },
  {
    "licenseId": "uuid-of-license",
    "isSandbox": false,
    "appId": "live-app-id-uuid",
    "authorizationCode": "live-bearer-token"
  }
]
```

Loop through the array:
- `isSandbox === true` → extract as `sandboxAppId` + `sandboxToken`
- `isSandbox === false` → extract as `liveAppId` + `liveToken`

---

### 4.4 Step 4 — Persist credentials

Save the following to your plugin/module configuration storage:

```json
{
  "license_id":             "uuid",
  "sandbox_app_id":         "uuid",
  "sandbox_token":          "jwt-string",
  "sandbox_webhook_secret": "generate-64-char-hex-random",
  "live_app_id":            "uuid",
  "live_token":             "jwt-string",
  "live_webhook_secret":    "generate-64-char-hex-random",
  "mode":                   "sandbox"
}
```

**Generate webhook secrets (once per environment, never overwrite):**
```php
// PHP
$sandboxWebhookSecret = bin2hex(random_bytes(32)); // 64-char hex

// Node.js
const crypto = require('crypto');
const secret = crypto.randomBytes(32).toString('hex');
```

---

### 4.5 Step 5 — Register webhook auth secret

After saving, call `PATCH /api/apps/{appId}` to register the webhook secret you generated. Paymenthood will include `Authorization: Bearer {secret}` in every webhook POST to your store.

```
PATCH {PAYMENT_APP_API_URL}/api/apps/{appId}
Authorization: Bearer {appToken}
Content-Type: application/json
```

```json
{
  "webhookAuthorizationHeaderScheme":    { "value": "Bearer" },
  "webhookAuthorizationHeaderParameter": { "value": "{webhookSecret}" }
}
```

Do this for both sandbox and live apps independently.

---

## 5. Credential Storage Schema

Store as a flat JSON/key-value object against your plugin configuration:

```json
{
  "license_id":             "xxxxxxxx-xxxx-xxxx-xxxx-xxxxxxxxxxxx",
  "sandbox_app_id":         "xxxxxxxx-xxxx-xxxx-xxxx-xxxxxxxxxxxx",
  "sandbox_token":          "eyJhb...long-jwt...",
  "sandbox_webhook_secret": "aabbccdd...64-hex-chars...",
  "live_app_id":            "xxxxxxxx-xxxx-xxxx-xxxx-xxxxxxxxxxxx",
  "live_token":             "eyJhb...long-jwt...",
  "live_webhook_secret":    "aabbccdd...64-hex-chars...",
  "mode":                   "sandbox",
  "order_status_success":   "paid",
  "order_status_pending":   "pending",
  "order_status_failed":    "failed",
  "order_status_cancelled": "cancelled"
}
```

**Active credential selection:**
```php
$isSandbox = ($config['mode'] ?? 'sandbox') === 'sandbox';
$appId  = $isSandbox ? $config['sandbox_app_id'] : $config['live_app_id'];
$token  = $isSandbox ? $config['sandbox_token']  : $config['live_token'];
$secret = $isSandbox ? $config['sandbox_webhook_secret'] : $config['live_webhook_secret'];
```

**Check if credentials are missing:**
```php
$needsSetup = empty($appId) || empty($token);
```

---

## 6. API Reference — All cURL Examples

### 6.1 GET /api/licenses/{licenseId}

Exchange the short-lived `authorizationCode` for persistent app credentials.

```bash
curl -X GET \
  "https://payment-app-service-stage-eje7arhbe0crhpcu.westeurope-01.azurewebsites.net/api/licenses/{licenseId}" \
  -H "Accept: text/plain" \
  -H "Authorization: Bearer {authorizationCode}"
```

**Response 200:**
```json
[
  {
    "licenseId":          "uuid",
    "isSandbox":          true,
    "appId":              "sandbox-app-uuid",
    "authorizationCode":  "sandbox-bearer-token"
  },
  {
    "licenseId":          "uuid",
    "isSandbox":          false,
    "appId":              "live-app-uuid",
    "authorizationCode":  "live-bearer-token"
  }
]
```

---

### 6.2 GET /api/apps/{appId}

Check if the merchant has connected at least one payment gateway.  
`isConnectFirstGateway: true` → gateway configured → show **Manage Gateways** button.  
`isConnectFirstGateway: false` → show **Complete Setup** button.

```bash
curl -X GET \
  "https://payment-app-service-stage-eje7arhbe0crhpcu.westeurope-01.azurewebsites.net/api/apps/{appId}" \
  -H "Accept: application/json" \
  -H "Authorization: Bearer {appToken}"
```

**Response 200:**
```json
{
  "appId": "uuid",
  "isConnectFirstGateway": true
}
```

---

### 6.3 PATCH /api/apps/{appId} — Register Webhook Auth

Tell Paymenthood which `Authorization` header to send when it POSTs webhooks to your store.

```bash
curl -X PATCH \
  "https://payment-app-service-stage-eje7arhbe0crhpcu.westeurope-01.azurewebsites.net/api/apps/{appId}" \
  -H "Accept: text/plain" \
  -H "Content-Type: application/json" \
  -H "Authorization: Bearer {appToken}" \
  -d '{
    "webhookAuthorizationHeaderScheme":    { "value": "Bearer" },
    "webhookAuthorizationHeaderParameter": { "value": "{64-char-webhook-secret}" }
  }'
```

**Response:** HTTP 200

---

### 6.4 GET /api/apps/{appId}/payment-profiles/payment-checkout-methods

Fetch the configured checkout methods and provider icons for this app.  
Used in: **admin gateway cards**, **frontend checkout icon strip**, **frontend payment card tiles**.

```bash
curl -X GET \
  "https://payment-app-service-stage-eje7arhbe0crhpcu.westeurope-01.azurewebsites.net/api/apps/{appId}/payment-profiles/payment-checkout-methods" \
  -H "Accept: text/plain" \
  -H "Authorization: Bearer {appToken}"
```

**Response 200:**
```json
[
  {
    "checkoutMethod": "CreditCard",
    "paymentCheckoutMethodItems": []
  },
  {
    "checkoutMethod": "ProviderHostedPage",
    "paymentCheckoutMethodItems": [
      {
        "paymentProfile": {
          "paymentProfileId": 42,
          "paymentProvider": {
            "provider":  "PayPal",
            "iconUri1":  "https://cdn.paymenthood.io/icons/paypal-color.svg",
            "iconUri2":  "https://cdn.paymenthood.io/icons/paypal-white.svg"
          }
        }
      }
    ]
  }
]
```

| Field | Meaning |
|-------|---------|
| `checkoutMethod = "CreditCard"` | Render a generic credit-card SVG icon tile |
| `checkoutMethod = "ProviderHostedPage"` | Render one tile per provider using their icon |
| `iconUri1` | Coloured icon — for **light backgrounds** |
| `iconUri2` | White/light icon — for **dark backgrounds** / dark pill |

---

### 6.5 GET /api/apps/providers

Fetch all providers available across the entire platform.  
**Public endpoint — no authentication required.**  
Cache this response for up to 24 hours.

```bash
curl -X GET \
  "https://payment-app-service-stage-eje7arhbe0crhpcu.westeurope-01.azurewebsites.net/api/apps/providers" \
  -H "Accept: application/json"
```

**Response 200:**
```json
[
  {
    "provider": "Stripe",
    "iconUri1": "https://cdn.paymenthood.io/icons/stripe-color.svg",
    "iconUri2": "https://cdn.paymenthood.io/icons/stripe-white.svg"
  },
  {
    "provider": "PayPal",
    "iconUri1": "https://cdn.paymenthood.io/icons/paypal-color.svg",
    "iconUri2": "https://cdn.paymenthood.io/icons/paypal-white.svg"
  }
]
```

---

### 6.6 POST /api/apps/{appId}/payments/hosted-page

Create a hosted payment session. Returns a `redirectUrl` to send the buyer to.

```bash
curl -X POST \
  "https://payment-service-stage-baauhwa0ghbjdzc7.westeurope-01.azurewebsites.net/api/apps/{appId}/payments/hosted-page" \
  -H "Content-Type: application/json" \
  -H "Accept: application/json" \
  -H "Authorization: Bearer {appToken}" \
  -d '{
    "referenceId": "ORDER-1234",
    "amount": 99.99,
    "currency": "USD",
    "autoCapture": true,
    "showPayRecurringInCheckout": false,
    "webhookUrl": "https://your-store.com/payment/webhook/paymenthood",
    "returnUrl":  "https://your-store.com/payment/return/paymenthood",
    "customerOrder": {
      "customer": {
        "customerId":         "USER-123",
        "accountCreatedTime": null,
        "firstName":          "John",
        "lastName":           "Doe",
        "email":              "john@example.com",
        "phoneNumber":        "+1-555-0100",
        "mobileNumber":       "+1-555-0100",
        "address": {
          "streetAddressLine1": "123 Main St",
          "streetAddressLine2": "",
          "zipCode":   "10001",
          "city":      "New York",
          "state":     "",
          "country":   "United States",
          "countryCode": "US"
        }
      },
      "orderId":     "ORDER-1234",
      "description": "Order #1234",
      "customId":    null,
      "amount": {
        "total":            99.99,
        "handling":         0,
        "insurance":        0,
        "discount":         5.00,
        "shipping":         8.00,
        "shippingDiscount": 0,
        "totalTax":         9.50
      },
      "items": [
        {
          "name":        "Blue Sneakers",
          "description": "",
          "amount":      87.49,
          "quantity":    1,
          "tax":         0,
          "sku":         "SKU-001",
          "category":    "PhysicalGoods"
        }
      ]
    }
  }'
```

**Response 200/201:**
```json
{
  "paymentId":      "pay-uuid",
  "paymentState":   "Created",
  "redirectUrl":    "https://checkout.paymenthood.io/sessions/abc123",
  "expirationTime": "2026-05-21T12:00:00Z"
}
```

`redirectUrl` — redirect the buyer here (or render it as the CTA button `href`).  
If `redirectUrl` is absent or the API call fails — log the error and display a disabled/error state button.

**Error responses to handle specifically:**
- HTTP 400 with `TypeName: "AppInactiveException"` → app license expired, show "Service Unavailable" (see [Section 11.1](#111-appinactiveexception-http-400))
- HTTP 400 with any other body → possibly "payment already used" for this order (see [Section 11.2](#112-payment-already-used-http-400))

---

### 6.7 GET /api/apps/{appId}/payments/referenceId:{orderId}

Retrieve an existing payment session by your order reference ID. Useful to check if a payment already exists for a given order (e.g., to recover a `redirectUrl` for a previously created session).

```bash
curl -X GET \
  "https://payment-service-stage.arthurcraftlab.com/api/apps/{appId}/payments/referenceId:{orderId}" \
  -H "Authorization: Bearer {token}" \
  -H "Content-Type: application/json"
```

**Response 200:**
```json
{
  "paymentId":      "pay-uuid",
  "paymentState":   "Created",
  "redirectUrl":    "https://checkout.paymenthood.io/sessions/abc123",
  "referenceId":    "1234",
  "amount":         99.99,
  "currency":       "USD"
}
```

**Usage:** When `POST /payments/hosted-page` returns HTTP 400, try fetching an existing payment for that order. If found and `paymentState` is still `"Created"`, reuse the `redirectUrl`.

---

## 7. Admin Area — Settings UI

Everything in this section runs **server-side** and is visible only to authenticated admins/merchants. It must never be accessible from the public frontend.

### 7.1 Fields Required

| Field key | Input type | Purpose |
|-----------|-----------|---------|
| `license_id` | Hidden | Paymenthood license UUID stored after activation |
| `sandbox_app_id` | Hidden | Sandbox app ID |
| `sandbox_token` | Hidden | Sandbox Bearer token |
| `sandbox_webhook_secret` | Hidden | Sandbox webhook validation secret |
| `live_app_id` | Hidden | Live app ID |
| `live_token` | Hidden | Live Bearer token |
| `live_webhook_secret` | Hidden | Live webhook validation secret |
| `mode` | Radio/toggle | `sandbox` or `live` |
| `order_status_success` | Text/select | Platform status to set on successful payment |
| `order_status_pending` | Text/select | Platform status for pending payments |
| `order_status_failed` | Text/select | Platform status for failed payments |
| `order_status_cancelled` | Text/select | Platform status for cancelled payments |

All credential fields must be stored programmatically — **never rendered as visible inputs to the admin**.

---

### 7.2 OAuth Connect Card HTML

**State: Not connected**

```html
<div class="ph-card ph-card-disconnected">
    <div class="ph-card-header">
        <div class="ph-logo-wrap">
            <img src="{logoLight}" class="ph-logo ph-logo-light" alt="Paymenthood">
            <img src="{logoDark}"  class="ph-logo ph-logo-dark"  alt="Paymenthood">
        </div>
        <span class="ph-card-disconnected-title">Action required: connect your Paymenthood account</span>
    </div>
    <div class="ph-card-body">
        <a href="{setupUrl}" class="ph-btn ph-btn-primary">
            &#128279;&nbsp;Connect to Paymenthood
        </a>
    </div>
</div>
```

Where `{setupUrl}` is:
```
{PANEL_URL}/auth/signin?returnUrl={urlencode(your-admin-settings-url)}&grantAuthorization=true
```

**Activation error — shown when the API call fails:**
```html
<div class="ph-alert ph-alert-danger">
    Activation failed: {errorMessage}
</div>
```

---

### 7.3 Gateway Status Cards HTML (Sandbox + Live)

**State: Connected**

Render two side-by-side cards — one for sandbox, one for live:

```html
<div class="ph-gateway-apps">

    <!-- SANDBOX CARD -->
    <div class="ph-gateway-card ph-gateway-card--sandbox ph-gateway-card--{ready|incomplete|disconnected}">
        <div class="ph-gateway-card__accent"></div>
        <div class="ph-gateway-card__body">

            <div class="ph-gateway-card__head">
                <span class="ph-gateway-card__icon">
                    <!-- Sandbox = beaker icon -->
                    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                         stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M10 2v6.5L4.5 18a2 2 0 0 0 1.7 3h11.6a2 2 0 0 0 1.7-3L14 8.5V2"/>
                        <path d="M9 2h6"/><path d="M7 14h10"/>
                    </svg>
                </span>
                <div class="ph-gateway-card__title-wrap">
                    <div class="ph-gateway-card__title">Sandbox</div>
                    <div class="ph-gateway-card__subtitle">Test environment for trial transactions</div>
                </div>
            </div>

            <div class="ph-gateway-card__status">
                <span class="ph-gateway-card__dot"></span>
                <span class="ph-gateway-card__status-text">{statusLabel}</span>
            </div>

            <!-- Button — varies by state (see table below) -->
            <a class="ph-btn {btnClass} ph-gateway-card__action" href="{url}" target="_blank" rel="noopener noreferrer">
                {buttonText}
            </a>

        </div>
    </div>

    <!-- LIVE CARD — same structure, mode="live" -->
    <div class="ph-gateway-card ph-gateway-card--live ph-gateway-card--{state}">
        <!-- icon = lightning bolt SVG -->
        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
             stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
            <path d="M13 2 4 14h7l-1 8 9-12h-7l1-8z"/>
        </svg>
        <!-- ... same structure ... -->
    </div>

</div>
```

**Card state logic:**

| `isConnected` | `isSetupCompleted` | State class | Button text | Button style |
|---|---|---|---|---|
| `false` | — | `disconnected` | Connect to Paymenthood | outline/secondary → links to `setupUrl` |
| `true` | `false` | `incomplete` | Complete Setup | warning/amber → opens app panel |
| `true` | `true` | `ready` | Manage Gateways | primary → opens app panel |

**`isSetupCompleted`** = `GET /api/apps/{appId}` returns `isConnectFirstGateway: true`.

**App panel deeplink:**
```
{PANEL_URL}/{appId}/gateways
e.g. https://black-cliff-07cabf01e.7.azurestaticapps.net/abc-123/gateways
```

---

### 7.4 Supported Providers Grid HTML

Fetched from the **public** providers API ([Section 6.5](#65-get-apiappsproviders)).  
Wrap in a visibility container that is hidden when the merchant is not yet connected:

```html
<div class="ph-connected-only">   <!-- hidden by JS until license_id is set -->
    <div class="ph-providers-card">
        <div class="ph-providers-grid">

            <!-- foreach $provider -->
            <div class="ph-provider-item" title="{providerName}">
                <img
                    src="{iconLight}"
                    data-light-src="{iconUri1}"
                    data-dark-src="{iconUri2}"
                    data-fallback-src="{iconUri2 or iconUri1}"
                    class="ph-provider-art"
                    alt="{providerName}"
                    loading="eager"
                    decoding="async"
                    onerror="if(this.dataset.fallbackSrc&&this.dataset.fallbackSrc!==this.src){this.src=this.dataset.fallbackSrc;this.dataset.fallbackSrc='';}"
                >
            </div>

        </div>
    </div>
</div>
```

- Default `src` = `iconUri1` (coloured, light background)
- JS swaps to `iconUri2` in dark mode
- `onerror` falls back to `iconUri2` if `iconUri1` fails to load
- SVG icons should be inlined as `data:image/svg+xml;base64,...` to avoid CORS issues

---

### 7.5 Admin CSS — setupbutton.css

Full stylesheet for the connect card and admin UI elements.

```css
/* ── Logo ── */
.ph-logo-wrap { flex-shrink: 0; line-height: 0; }
.ph-logo { height: 40px; }
.ph-logo-dark  { display: none; }
.ph-logo-light { display: block; }

/* ── Connect card — disconnected state ── */
.ph-card-disconnected {
    max-width: 720px;
    border: 1px solid #000;
    box-shadow: none;
    border-radius: 8px;
    overflow: hidden;
}
.ph-card-disconnected-header {
    display: flex;
    align-items: center;
    gap: 12px;
    padding: 14px 18px;
    background: linear-gradient(180deg, #f7f8fa 0%, #eef2f6 100%);
    border-bottom: 1px solid #e3e8ee;
    font-weight: 600;
}
.ph-card-disconnected-title { color: #14213d; }
.ph-card-disconnected-body  { background: #ffffff; padding: 16px 18px; }

/* ── Connect card — connected state ── */
.ph-card-connected {
    border: 1px solid #000;
    box-shadow: none;
}
.ph-card-connected-header {
    background: linear-gradient(180deg, #f4f9ff 0%, #e8f1ff 100%);
    border-bottom: 1px solid #d4e4ff;
}
.ph-card-connected-title { color: #1d4ed8; }

/* ── Log path ── */
.ph-log-path {
    margin: 0;
    font-family: monospace;
    font-size: 11px;
    white-space: normal;
    overflow-wrap: anywhere;
}

/* ── Provider icon visibility ── */
.ph-provider-light { display: block; }
.ph-provider-dark  { display: none; }

/* ── Dark mode ── */
@media (prefers-color-scheme: dark) {
    .ph-logo-light { display: none !important; }
    .ph-logo-dark  { display: block !important; }

    .ph-card-disconnected-header {
        background: linear-gradient(180deg, #1e293b 0%, #111827 100%);
        border-bottom-color: #334155;
    }
    .ph-card-connected { border-color: #1d4ed8; }
    .ph-card-connected-header {
        background: linear-gradient(180deg, #172554 0%, #1e3a8a 100%);
        border-bottom-color: #2563eb;
    }
    .ph-card-connected-title    { color: #dbeafe; }
    .ph-card-disconnected-title { color: #e5e7eb; }
    .ph-card-disconnected-body  { background: #0f172a; }
    .ph-provider-light { display: none !important; }
    .ph-provider-dark  { display: block !important; }
}

/* Bootstrap 5 / explicit dark class */
[data-bs-theme="dark"] .ph-logo-light,
.dark-theme .ph-logo-light { display: none !important; }

[data-bs-theme="dark"] .ph-logo-dark,
.dark-theme .ph-logo-dark  { display: block !important; }

[data-bs-theme="dark"] .ph-card-disconnected-header,
.dark-theme .ph-card-disconnected-header {
    background: linear-gradient(180deg, #1e293b 0%, #111827 100%);
    border-bottom-color: #334155;
}
[data-bs-theme="dark"] .ph-card-connected,
.dark-theme .ph-card-connected { border-color: #1d4ed8; }

[data-bs-theme="dark"] .ph-card-connected-header,
.dark-theme .ph-card-connected-header {
    background: linear-gradient(180deg, #172554 0%, #1e3a8a 100%);
    border-bottom-color: #2563eb;
}
[data-bs-theme="dark"] .ph-card-connected-title,
.dark-theme .ph-card-connected-title { color: #dbeafe; }

[data-bs-theme="dark"] .ph-card-disconnected-title,
.dark-theme .ph-card-disconnected-title { color: #e5e7eb; }

[data-bs-theme="dark"] .ph-card-disconnected-body,
.dark-theme .ph-card-disconnected-body { background: #0f172a; }

[data-bs-theme="dark"] .ph-provider-light,
.dark-theme .ph-provider-light { display: none !important; }

[data-bs-theme="dark"] .ph-provider-dark,
.dark-theme .ph-provider-dark  { display: block !important; }
```

---

### 7.6 Admin CSS — providers.css

```css
/* ── Gateway apps grid (2 columns) ── */
.ph-gateway-apps {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 1rem;
    width: 100%;
    max-width: 720px;
}

/* ── Individual gateway card ── */
.ph-gateway-card {
    position: relative;
    display: flex;
    overflow: hidden;
    border: 1px solid #000;
    border-radius: 10px;
    background: #ffffff;
}

/* Left accent bar */
.ph-gateway-card__accent { width: 6px; flex: 0 0 6px; }
.ph-gateway-card--sandbox .ph-gateway-card__accent { background: #f59e0b; }
.ph-gateway-card--live    .ph-gateway-card__accent { background: #16a34a; }

.ph-gateway-card__body {
    flex: 1 1 auto;
    padding: 1rem 1.1rem;
    display: flex;
    flex-direction: column;
    gap: 0.75rem;
}

.ph-gateway-card__head {
    display: flex;
    align-items: center;
    gap: 0.7rem;
}

.ph-gateway-card__icon {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: 36px;
    height: 36px;
    border-radius: 8px;
    flex-shrink: 0;
}
.ph-gateway-card__icon svg { width: 20px; height: 20px; }
.ph-gateway-card--sandbox .ph-gateway-card__icon { background: #fef3c7; color: #b45309; }
.ph-gateway-card--live    .ph-gateway-card__icon { background: #dcfce7; color: #15803d; }

.ph-gateway-card__title    { font-size: 1rem; font-weight: 700; color: #0f172a; line-height: 1.2; }
.ph-gateway-card__subtitle { margin-top: 2px; font-size: 0.75rem; color: #64748b; line-height: 1.3; }

.ph-gateway-card__status {
    display: flex;
    align-items: center;
    gap: 0.5rem;
    font-size: 0.8rem;
    color: #475569;
}

/* Status dot */
.ph-gateway-card__dot {
    width: 8px; height: 8px;
    border-radius: 50%;
    background: #94a3b8;
    box-shadow: 0 0 0 3px rgba(148,163,184,.18);
}
.ph-gateway-card--ready        .ph-gateway-card__dot { background: #16a34a; box-shadow: 0 0 0 3px rgba(22,163,74,.18); }
.ph-gateway-card--incomplete   .ph-gateway-card__dot { background: #f59e0b; box-shadow: 0 0 0 3px rgba(245,158,11,.18); }
.ph-gateway-card--disconnected .ph-gateway-card__dot { background: #94a3b8; }

.ph-gateway-card__action { align-self: flex-start; font-weight: 600; }

/* ── Providers card ── */
.ph-providers-card {
    width: 100%;
    max-width: 720px;
    overflow: hidden;
    border: 1px solid #000;
    box-shadow: none;
    background: linear-gradient(180deg, #ffffff 0%, #f8fbff 100%);
}
.ph-providers-card-body { padding: 0.85rem 1rem; }

/* 4-column icon grid, max 4 rows visible before scroll */
.ph-providers-grid {
    display: grid;
    grid-template-columns: repeat(4, minmax(0, 1fr));
    gap: 0.85rem 1rem;
    max-height: calc((42px + 0.6rem) * 4 + 0.85rem * 3);
    overflow-y: auto;
    padding-right: 0.25rem;
}

.ph-provider-item {
    display: flex;
    align-items: center;
    justify-content: center;
    min-height: 42px;
    padding: 0.3rem;
}
.ph-provider-art {
    max-width: 100%;
    max-height: 28px;
    object-fit: contain;
}
.ph-providers-empty { margin: 0; color: #64748b; }

/* Dark mode overrides */
[data-bs-theme="dark"] .ph-providers-card,
.dark-theme .ph-providers-card { border-color: #1d4ed8; background: #0f172a; }

[data-bs-theme="dark"] .ph-gateway-card,
.dark-theme .ph-gateway-card { border-color: #1d4ed8; background: #0f172a; }

[data-bs-theme="dark"] .ph-gateway-card__title,
.dark-theme .ph-gateway-card__title { color: #e5e7eb; }

[data-bs-theme="dark"] .ph-gateway-card__subtitle,
[data-bs-theme="dark"] .ph-gateway-card__status,
.dark-theme .ph-gateway-card__subtitle,
.dark-theme .ph-gateway-card__status { color: #94a3b8; }

[data-bs-theme="dark"] .ph-gateway-card--sandbox .ph-gateway-card__icon,
.dark-theme .ph-gateway-card--sandbox .ph-gateway-card__icon {
    background: rgba(245,158,11,.18); color: #fbbf24;
}
[data-bs-theme="dark"] .ph-gateway-card--live .ph-gateway-card__icon,
.dark-theme .ph-gateway-card--live .ph-gateway-card__icon {
    background: rgba(22,163,74,.2); color: #4ade80;
}

/* Responsive */
@media (max-width: 991px) {
    .ph-gateway-apps { grid-template-columns: 1fr; }
}
```

---

### 7.7 Admin JS — setupbutton.js

Runs on page load. Handles three concerns:

```javascript
document.addEventListener('DOMContentLoaded', function () {

    // ── 1. Dark-mode provider image swap ──────────────────────────

    var isDarkTheme = function () {
        var root = document.documentElement;
        if (root.getAttribute('data-bs-theme') === 'dark'
            || document.body.classList.contains('dark-theme')) {
            return true;
        }
        return window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches;
    };

    var initProviderImages = function () {
        var useDark = isDarkTheme();
        document.querySelectorAll('.ph-provider-art').forEach(function (img) {
            var lightSrc  = img.dataset.lightSrc || '';
            var darkSrc   = img.dataset.darkSrc  || '';
            var preferred = useDark ? (darkSrc  || lightSrc) : (lightSrc || darkSrc);
            var fallback  = useDark ? (lightSrc || '')       : (darkSrc  || '');

            if (preferred) {
                img.dataset.fallbackSrc = fallback;
                if (img.getAttribute('src') !== preferred) {
                    img.setAttribute('src', preferred);
                }
            }
        });
    };

    initProviderImages();

    // ── 2. Show/hide "connected-only" sections based on license_id ─
    // Adapt the selector to match your platform's field naming convention.
    var licenseInput = document.querySelector('[name="settings[license_id]"]')
                    || document.querySelector('[name="jform[params][license_id]"]')
                    || document.querySelector('[name="license_id"]');

    if (!licenseInput) { return; }

    var connectedRows = [];
    document.querySelectorAll('.ph-connected-only').forEach(function (el) {
        var row = el.closest('.form-group, .control-group, .mb-3, fieldset');
        if (row) { connectedRows.push(row); }
        else     { connectedRows.push(el); }
    });

    var syncVisibility = function () {
        var connected = licenseInput.value.trim() !== '';
        connectedRows.forEach(function (row) {
            row.style.display = connected ? '' : 'none';
        });
    };

    syncVisibility();

    // Watch for programmatic value changes (e.g., after OAuth callback saves the value)
    var observer = new MutationObserver(syncVisibility);
    observer.observe(licenseInput, { attributes: true, attributeFilter: ['value'] });
    licenseInput.addEventListener('change', syncVisibility);

    // ── 3. Theme-change listener ───────────────────────────────────

    if (window.matchMedia) {
        window.matchMedia('(prefers-color-scheme: dark)').addEventListener('change', initProviderImages);
    }

    var themeObserver = new MutationObserver(initProviderImages);
    themeObserver.observe(document.documentElement, { attributes: true, attributeFilter: ['data-bs-theme', 'class'] });
    themeObserver.observe(document.body, { attributes: true, attributeFilter: ['class'] });

});
```

---

## 8. Frontend (Client Area) — Checkout Flow

Everything in this section runs on the **public** site, visible to buyers.

### 8.1 Step 1 — Signal platform to proceed to payment

When your platform's checkout confirms the order, signal that the payment step should begin. In event-driven platforms this usually means setting a flag like `proceed = 1` or calling a method on a payment handler object. No Paymenthood API is called yet.

Guard: if `appId` or `token` is missing (credentials not configured), **do not proceed** — log an error and show a "payment unavailable" message instead.

---

### 8.2 Step 2 — Create hosted payment session

In the payment rendering step, call the hosted-page API ([Section 6.6](#66-post-apiv1appsappidpaymentshosted-page)) with the order data.

**Language file note:** If your platform has separate admin/frontend language loading, explicitly load the payment plugin's language file for the frontend context before rendering any translated strings.

**URL patterns to pass in the API call:**

```php
$siteBase  = 'https://your-store.com/';

// URL Paymenthood sends the buyer back to after payment
$returnUrl = $siteBase . 'payment/return/paymenthood';

// URL Paymenthood sends the buyer to when they cancel
$cancelUrl = $siteBase . 'payment/cancel/paymenthood';

// URL Paymenthood calls server-to-server on payment events
$webhookUrl = $siteBase . 'payment/webhook/paymenthood?pid=' . $paymentMethodId;
```

---

### 8.3 Step 3 — Render the Payment Card

Call `fetchCheckoutMethods(appId, token)` to get the provider list, then build the HTML card with the `redirectUrl` as the CTA `href`.

If `redirectUrl` is null (API error), render the button as disabled with an error state.

---

### 8.4 Payment Card HTML Structure

```html
<!-- Localhost warning — only render when the store URL is localhost/private IP -->
<div id="ph-localhost-warn"> ... </div>

<!-- Inline styles -->
<style> ... (see Section 8.5) ... </style>

<div id="ph-wrap">
  <div id="ph-card">

    <!-- Dark gradient header -->
    <div id="ph-card-header">
      <div class="ph-brand">
        <img src="{base64-or-url-of-dark-logo}" alt="Paymenthood" class="ph-brand-logo">
      </div>
    </div>

    <!-- Card body -->
    <div id="ph-card-body">

      <!-- Provider / method tiles (4-column grid) -->
      <div class="ph-methods">

        <!-- Credit card tile -->
        <div class="ph-method-tile">
          <span class="ph-icon ph-icon-card">
            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                 stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round">
              <rect x="1" y="4" width="22" height="16" rx="2" ry="2"/>
              <line x1="1" y1="10" x2="23" y2="10"/>
              <line x1="5" y1="15" x2="9" y2="15"/>
            </svg>
          </span>
        </div>

        <!-- Provider tile (iconUri1 = coloured icon, light background) -->
        <div class="ph-method-tile">
          <span class="ph-icon">
            <img src="{iconUri1}" alt="{providerName}" class="ph-provider-logo">
          </span>
        </div>

        <!-- Provider tile (only iconUri2 available — white icon, use dark pill) -->
        <div class="ph-method-tile">
          <span class="ph-icon">
            <span class="ph-dark-pill">
              <img src="{iconUri2}" alt="{providerName}" class="ph-provider-logo">
            </span>
          </span>
        </div>

      </div>

      <!-- Divider -->
      <div class="ph-divider"></div>

      <!-- Redirect notice -->
      <div class="ph-redirect-msg">
        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
             stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
          <circle cx="12" cy="12" r="10"/>
          <line x1="12" y1="8" x2="12" y2="12"/>
          <line x1="12" y1="16" x2="12.01" y2="16"/>
        </svg>
        <span>You will be redirected to Paymenthood in order to perform and complete your payment securely.</span>
      </div>

      <!-- CTA: link when redirectUrl available, disabled button when not -->
      <a href="{redirectUrl}" id="ph_pay_btn">
        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
             stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
          <path d="M5 12h14"/><path d="m12 5 7 7-7 7"/>
        </svg>
        Continue to pay
      </a>

    </div>
  </div>
</div>
```

**Icon rendering rules:**

| Condition | Render as |
|-----------|-----------|
| `iconUri1` available | `<img src="{iconUri1}">` directly |
| Only `iconUri2` available | `<img src="{iconUri2}">` inside `.ph-dark-pill` (dark background pill) |
| Neither available | Skip tile entirely |
| Icon URL must start with `https://` or `data:image/` | Otherwise reject (XSS guard) |

---

### 8.5 Payment Card Inline CSS

Inject this as an inline `<style>` block immediately before the card HTML:

```css
#ph-wrap {
    max-width: 460px;
    margin: 32px auto;
    padding: 0 16px;
    font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
}

#ph-card {
    background: #fff;
    border-radius: 24px;
    border: 1.5px solid rgba(99, 91, 255, .18);
    box-shadow:
        0 0 0 4px rgba(99, 91, 255, .06),
        0 8px 40px rgba(15, 23, 42, .13),
        0 2px 8px rgba(99, 91, 255, .08);
    overflow: hidden;
}

/* Header — dark gradient with logo */
#ph-card-header {
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding: 20px 24px;
    background: linear-gradient(135deg, #0f172a 0%, #1e3a5f 100%);
}
#ph-card-header .ph-brand { display: flex; align-items: center; }
#ph-card-header .ph-brand-logo {
    display: block !important;
    flex: 0 0 auto;
    height: 56px !important;
    min-height: 56px !important;
    max-height: 56px !important;
    width: auto !important;
    max-width: none !important;
}

/* Body */
#ph-card-body { padding: 24px; }

/* Provider/method tiles — 4 columns */
.ph-methods {
    display: grid;
    grid-template-columns: repeat(4, 1fr);
    gap: 10px;
    margin-bottom: 24px;
}
.ph-method-tile {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: 100%;
    height: 68px;
    padding: 8px;
    border: 1.5px solid #e2e8f0;
    border-radius: 14px;
    background: #f8fafc;
}
.ph-method-tile .ph-icon {
    display: flex;
    align-items: center;
    justify-content: center;
    width: 100%;
    height: 100%;
}
.ph-icon-card svg { width: 40px; height: 40px; color: #334155; }
.ph-provider-logo { display: block; max-height: 40px; max-width: 64px; width: auto; object-fit: contain; }

/* Dark pill — wraps white icons */
.ph-dark-pill {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: 56px;
    height: 40px;
    border-radius: 8px;
    background: #1e293b;
    padding: 5px;
}
.ph-dark-pill .ph-provider-logo { max-height: 30px; max-width: 46px; }

/* Divider */
.ph-divider { height: 1px; background: #f1f5f9; margin: 0 0 20px; }

/* Redirect info notice */
.ph-redirect-msg {
    display: flex;
    align-items: flex-start;
    gap: 10px;
    margin-bottom: 20px;
    padding: 12px 14px;
    border-radius: 12px;
    background: #f8fafc;
    border: 1px solid #e2e8f0;
}
.ph-redirect-msg svg  { flex-shrink: 0; width: 15px; height: 15px; margin-top: 2px; color: #64748b; }
.ph-redirect-msg span { font-size: 13px; line-height: 1.55; color: #64748b; }

/* CTA button / link */
#ph_pay_btn {
    display: flex;
    align-items: center;
    justify-content: center;
    gap: 8px;
    width: 100%;
    padding: 14px;
    border: 0;
    border-radius: 14px;
    background: linear-gradient(135deg, #1d4ed8 0%, #0f172a 100%);
    color: #fff;
    font-size: 15px;
    font-weight: 700;
    cursor: pointer;
    letter-spacing: -.01em;
    transition: opacity .15s, transform .1s;
    text-decoration: none;
    box-sizing: border-box;
}
#ph_pay_btn:hover  { opacity: .92; transform: translateY(-1px); }
#ph_pay_btn:active { transform: translateY(0); }
#ph_pay_btn svg    { width: 16px; height: 16px; }

/* Responsive — 2 columns below 380px */
@media (max-width: 380px) {
    .ph-methods { grid-template-columns: repeat(2, 1fr); }
    .ph-provider-logo { max-height: 34px; max-width: 54px; }
}
```

---

### 8.6 Provider Icon Strip (Checkout Payment List)

Many platforms render a payment method selection list before the payment page (e.g., a radio-button list). Injecting small provider icons next to the Paymenthood option improves recognition.

**How to inject:**
1. On the checkout page — before the response is sent to the browser — look up the Paymenthood payment method's DB ID.
2. Inject the following JS snippet into the page head or body.
3. The JS fires after DOM ready, finds the radio input for Paymenthood, appends an icon strip.

**Injected JS snippet:**

```javascript
(function () {
    // Adapt these two values for your platform:
    var ajaxUrl = "https://your-store.com/payment/checkout-methods/paymenthood";
    // ^ your endpoint that proxies GET /api/apps/{appId}/payment-checkout-methods

    // Change the selector to match your platform's payment radio input:
    var radioSelector = 'input[name="payment_method"][value="paymenthood"]';

    function init() {
        var radio    = document.querySelector(radioSelector);
        if (!radio)  return;

        var label    = radio.closest('label');
        if (!label)  return;
        var controls = label.parentElement;
        if (!controls) return;

        // Inject icon strip CSS (once)
        if (!document.getElementById('phh-ico-css')) {
            var s = document.createElement('style');
            s.id  = 'phh-ico-css';
            s.textContent =
                '.phh-icons{display:inline-flex;flex-wrap:wrap;align-items:center;gap:6px;margin-left:10px;vertical-align:middle}'
              + '.phh-icons img{height:20px;width:auto;max-width:48px;object-fit:contain;vertical-align:middle}'
              + '.phh-icons .phh-cc{display:inline-flex;align-items:center}'
              + '.phh-icons .phh-cc svg{height:18px;width:auto;color:#374151;vertical-align:middle}';
            document.head.appendChild(s);
        }

        // Create the strip element and insert after the label
        var strip       = document.createElement('span');
        strip.className = 'phh-icons';
        strip.id        = 'phh-icons-strip';
        if (label.nextSibling) {
            controls.insertBefore(strip, label.nextSibling);
        } else {
            controls.appendChild(strip);
        }

        // Fetch checkout methods and build icon HTML
        fetch(ajaxUrl, { credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (methods) {
                if (!Array.isArray(methods)) return;
                var html = '';

                methods.forEach(function (group) {
                    var method = group.checkoutMethod || '';
                    var items  = group.paymentCheckoutMethodItems || [];

                    if (method === 'CreditCard') {
                        // Generic credit-card SVG
                        html += '<span class="phh-cc">'
                              + '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="24" height="18"'
                              + ' fill="none" stroke="currentColor" stroke-width="1.5"'
                              + ' stroke-linecap="round" stroke-linejoin="round">'
                              + '<rect x="1" y="4" width="22" height="16" rx="2" ry="2"/>'
                              + '<line x1="1" y1="10" x2="23" y2="10"/>'
                              + '<line x1="5" y1="15" x2="9" y2="15"/>'
                              + '</svg></span>';

                    } else if (method === 'ProviderHostedPage') {
                        items.forEach(function (item) {
                            var profile = item && item.paymentProfile;
                            if (!profile) return;
                            var prov    = profile.paymentProvider;
                            if (!prov)   return;

                            var iconUrl = prov.iconUri1 || prov.iconUri2 || '';
                            var name    = (prov.provider || '');

                            // Security: only allow https:// or data: URIs
                            if (iconUrl
                                && (iconUrl.indexOf('https://') === 0
                                    || iconUrl.indexOf('data:image/') === 0)) {
                                html += '<img src="' + iconUrl
                                      + '" alt="' + name.replace(/"/g, '&quot;')
                                      + '" title="' + name.replace(/"/g, '&quot;') + '">';
                            }
                        });
                    }
                });

                strip.innerHTML = html;
            })
            .catch(function () { /* silently ignore — icons are non-critical */ });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
```

**What to implement on your server for `ajaxUrl`:**

A lightweight endpoint that:
1. Loads the active `appId` + `token` from your credential store.
2. Calls `GET /api/apps/{appId}/payment-profiles/payment-checkout-methods`.
3. Returns the JSON response verbatim (or an empty array `[]` on any error).
4. No CSRF check required — read-only, non-sensitive UI data.

---

### 8.7 Localhost Warning Banner

Display this **above the payment card** when the store's public URL resolves to localhost or a private IP range. Paymenthood webhooks cannot reach private network addresses.

**Detection (PHP):**
```php
function isLocalhostUrl(string $url): bool {
    $host = strtolower(rtrim((string) parse_url($url, PHP_URL_HOST), '.'));

    if (in_array($host, ['localhost', '127.0.0.1', '::1'], true)) {
        return true;
    }

    if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
        $long = ip2long($host);
        return ($long & 0xFF000000) === 0x0A000000   // 10.0.0.0/8
            || ($long & 0xFFF00000) === 0xAC100000   // 172.16.0.0/12
            || ($long & 0xFFFF0000) === 0xC0A80000   // 192.168.0.0/16
            || ($long & 0xFF000000) === 0x7F000000;  // 127.0.0.0/8
    }

    return false;
}

$isLocalhost = isLocalhostUrl($yourSiteBaseUrl)
    || isLocalhostUrl('http://' . ($_SERVER['HTTP_HOST'] ?? '') . '/');
```

**Warning banner HTML + CSS:**
```html
<style>
  #ph-localhost-warn {
    display: flex; gap: 12px;
    max-width: 460px; margin: 0 auto 18px;
    padding: 14px 16px;
    border-radius: 14px;
    background: #fffbeb;
    border: 1.5px solid #f59e0b;
    font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
    box-sizing: border-box;
  }
  #ph-localhost-warn p        { margin: 4px 0 10px; font-size: 13px; line-height: 1.55; color: #78350f; }
  #ph-localhost-warn strong   { color: #92400e; }
  #ph-localhost-warn a        { font-size: 13px; font-weight: 600; color: #b45309; text-decoration: underline; }
  #ph-localhost-warn-title    { font-size: 13px; font-weight: 700; color: #92400e; margin: 0; }
</style>

<div id="ph-localhost-warn">
    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
         stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"
         style="flex-shrink:0;width:20px;height:20px;color:#b45309;margin-top:1px">
        <path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/>
        <line x1="12" y1="9" x2="12" y2="13"/>
        <line x1="12" y1="17" x2="12.01" y2="17"/>
    </svg>
    <div>
        <p id="ph-localhost-warn-title">Webhook delivery unavailable</p>
        <p>Your store is running on a <strong>localhost / private network URL</strong>.
           Payment webhooks cannot reach this address from outside your machine.
           Use a public domain or a tunnel (Cloudflare Tunnel, ngrok) before
           accepting live payments.</p>
        <a href="https://github.com/paymenthood/paymenthood-docs/blob/main/CLOUDFLARE-TUNNEL-INSTRUCTIONS.md"
           target="_blank" rel="noopener noreferrer">
            Learn how to set up a Cloudflare Tunnel &rarr;
        </a>
    </div>
</div>
```

---

### 8.8 Sandbox Badge

When the plugin is in sandbox mode, display a prominent amber/yellow badge inline with the Order ID in both the payment card and the confirmation/result card. This makes it immediately obvious to developers and testers that they are in test mode.

**Detection:**
```php
$isSandbox = (int) $config['sandbox'] === 1;
```

**Badge HTML (payment card — inside `.ph-order-ref`):**
```html
<span class="ph-sandbox-badge">
  <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
       stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
    <path d="M12 9v4"/>
    <path d="M10.363 3.591l-8.106 13.534a1.914 1.914 0 0 0 1.636 2.871h16.214a1.914 1.914 0 0 0 1.636-2.87L13.637 3.59a1.914 1.914 0 0 0-3.274 0z"/>
    <path d="M12 17h.01"/>
  </svg>
  Sandbox
</span>
```

**Badge CSS (payment card):**
```css
.ph-sandbox-badge {
    display: inline-flex;
    align-items: center;
    gap: 4px;
    padding: 4px 10px;
    border-radius: 6px;
    background: rgba(251, 191, 36, .15);
    border: 1px solid rgba(251, 191, 36, .4);
    color: #b45309;
    font-size: 11px;
    font-weight: 700;
    letter-spacing: .04em;
    text-transform: uppercase;
}
.ph-sandbox-badge svg { width: 12px; height: 12px; flex-shrink: 0; }
```

**Badge CSS (result/confirmation card) — uses `.phrc-sandbox` class:**
```css
.phrc-sandbox {
    display: inline-flex;
    align-items: center;
    gap: 4px;
    margin-top: 12px;
    padding: 4px 10px;
    border-radius: 6px;
    background: rgba(251, 191, 36, .15);
    border: 1px solid rgba(251, 191, 36, .4);
    color: #b45309;
    font-size: 11px;
    font-weight: 700;
    letter-spacing: .04em;
    text-transform: uppercase;
}
.phrc-sandbox svg { width: 12px; height: 12px; flex-shrink: 0; }
```

**Placement in payment card:**
```html
<div class="ph-order-ref">
  <!-- sandbox badge appears first (if sandbox mode) -->
  <span class="ph-sandbox-badge">...</span>
  <span>
    <svg><!-- clipboard icon --></svg>
    Order #1234
  </span>
</div>
```

The `.ph-order-ref` container uses flexbox to align items inline:
```css
.ph-order-ref {
    display: flex;
    align-items: center;
    justify-content: center;
    gap: 8px;
    margin-bottom: 16px;
    font-size: 13px;
    color: #64748b;
}
```

**Placement in result/confirmation card:**
```html
<div class="phrc-row">
  <span class="phrc-lbl">Order ID</span>
  <span class="phrc-val">
    <span class="phrc-sandbox"><!-- same SVG -->Sandbox</span>
    #1234
  </span>
</div>
```

---

### 8.9 Service Unavailable State (Empty Checkout Methods)

When `fetchCheckoutMethods(appId, token)` returns an empty array or the rendered `$cards` HTML is empty, do **not** show the "Continue to Pay" button. Instead, render a stripped-down card with only the Paymenthood header and an informational message.

**Condition:**
```php
if (empty($methods) || $cards === '') {
    // Render simplified card with unavailable message — no pay button
}
```

**HTML structure:**
```html
<style>/* same payment card CSS as normal */</style>
<div id="ph-wrap">
  <div id="ph-card">
    <div id="ph-card-header">
      <div class="ph-brand">
        <img src="{logoBase64}" alt="Paymenthood" class="ph-brand-logo">
      </div>
    </div>
    <div id="ph-card-body">
      <div class="ph-redirect-msg" style="margin-bottom:0">
        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
             stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
          <circle cx="12" cy="12" r="10"/>
          <line x1="12" y1="8" x2="12" y2="12"/>
          <line x1="12" y1="16" x2="12.01" y2="16"/>
        </svg>
        <span>Payment service is temporarily unavailable. Please try again later.</span>
      </div>
    </div>
  </div>
</div>
```

**Key differences from normal card:**
- No provider tiles (`.ph-methods` grid is omitted)
- No divider
- No order ref row
- No "Continue to Pay" button
- The info message uses the existing `.ph-redirect-msg` styles with `margin-bottom:0`

---

## 9. Callback URLs & Webhook Handling

### 9.1 Return URL

The URL Paymenthood redirects the buyer to after the payment page (success **or** failure).

```
https://your-store.com/payment/return/paymenthood
```

Query params Paymenthood may append: `paymentKey`, `paymentId` (informational only).

**What to do here:**
- Log the buyer's return.
- Do **not** change the order status here — wait for the webhook to confirm.
- Show the buyer a "thank you / processing" page.

---

### 9.2 Cancel URL

The URL Paymenthood redirects the buyer to when they click "Cancel" on the hosted page.

```
https://your-store.com/payment/cancel/paymenthood
```

**What to do here:**
- Log the cancellation.
- Restore the buyer's cart if your platform requires it.
- Redirect to the cart/checkout page with an appropriate message.

---

### 9.3 Webhook / IPN

Server-to-server notification sent by Paymenthood. This is the **authoritative** source of truth for order status changes.

```
POST https://your-store.com/payment/webhook/paymenthood
Authorization: Bearer {webhookSecret}
Content-Type: application/json
```

**Validation steps:**
```php
// 1. Read the Authorization header
$authHeader = $_SERVER['HTTP_AUTHORIZATION']
    ?? (function_exists('getallheaders') ? (getallheaders()['Authorization'] ?? '') : '');

$receivedToken = '';
if (stripos($authHeader, 'Bearer ') === 0) {
    $receivedToken = substr($authHeader, 7);
}

// 2. Compare using constant-time comparison (prevents timing attacks)
$storedSecret = $config['sandbox_webhook_secret']; // or live, based on mode
if (!hash_equals($storedSecret, $receivedToken)) {
    http_response_code(401);
    exit;
}

// 3. Parse body
$rawBody = file_get_contents('php://input');
$data    = json_decode($rawBody, true);
if (!is_array($data)) {
    http_response_code(400);
    exit;
}

// 4. Process (update order status)
$paymentState = strtolower($data['paymentState'] ?? $data['status'] ?? '');
$orderId      = (int) ($data['referenceId'] ?? $data['order_id'] ?? 0);

// 5. Respond immediately
http_response_code(200);
echo json_encode(['received' => true]);
```

---

### 9.4 Webhook Payload Schema

```json
{
  "paymentId":    "pay-uuid",
  "paymentState": "Completed",
  "referenceId":  "ORDER-1234",
  "order_id":     1234
}
```

| Field | Notes |
|-------|-------|
| `paymentState` | Primary field — see status mapping below |
| `status` | Legacy fallback if `paymentState` absent |
| `referenceId` | Your order ID (string) — primary |
| `order_id` | Legacy fallback (integer) |

---

### 9.5 Order Status Mapping

```
paymentState (lowercase)              → your order status
─────────────────────────────────────────────────────────
"completed", "captured", "success",
"paid"                                → SUCCESS / PAID
"pending", "created"                  → PENDING
anything else                         → FAILED
```

```php
$newStatus = match (strtolower($paymentState)) {
    'completed', 'captured', 'success', 'paid' => $config['order_status_success'],
    'pending', 'created'                        => $config['order_status_pending'],
    default                                     => $config['order_status_failed'],
};
```

---

## 10. Payment Result / Confirmation Card

After the buyer returns from Paymenthood (via the return URL), render a styled confirmation card showing the payment outcome. This replaces any default platform "thank you" message with a rich Paymenthood-branded card.

### 10.1 Result Card States

The card has four visual states based on the payment outcome:

| State | Header gradient | Icon | Header title | Badge |
|-------|-----------------|------|--------------|-------|
| **Captured / Success** | `#065f46 → #047857` (green) | Checkmark | Payment Confirmed | `background:#059669` "Captured" |
| **Failed** | `#7f1d1d → #991b1b` (red) | X circle | Payment Failed | `background:#dc2626` "Failed" |
| **Pending / Created** | `#1e3a5f → #1e40af` (blue) | Clock | Payment Processing | `background:#2563eb` "Processing" |
| **Service Unavailable** | `#7f1d1d → #991b1b` (red) | Info circle | Service Unavailable | N/A — different card |

**Determining the state:**

After the buyer returns via the return URL, query the Paymenthood API to check the actual payment status:

```php
// Call GET /api/apps/{appId}/payments/referenceId:{orderId}
$response = $httpClient->get(
    PAYMENT_API_URL . "/api/apps/{$appId}/payments/referenceId:{$orderId}",
    ['Authorization' => "Bearer {$token}"]
);

$paymentData = json_decode($response->body, true);
$paymentState = strtolower($paymentData['paymentState'] ?? '');

// Map to display state
$isConfirmed = in_array($paymentState, ['completed', 'captured', 'success', 'paid'], true);
$isFailed    = in_array($paymentState, ['failed', 'declined', 'expired', 'voided'], true);
$isPending   = !$isConfirmed && !$isFailed; // includes "created", "pending"
```

---

### 10.2 Result Card HTML Structure

```html
<style>
/* --- Result card CSS (see Section 10.3) --- */
</style>

<div class="phrc">
  <!-- Header: colored gradient based on state -->
  <div class="phrc-top">
    <div class="phrc-check">
      <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24"
           stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
        <!-- Icon path changes by state:
             Success: <polyline points="20 6 9 17 4 12"/>
             Failed:  <circle cx="12" cy="12" r="10"/><line x1="15" y1="9" x2="9" y2="15"/><line x1="9" y1="9" x2="15" y2="15"/>
             Pending: <circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/>
        -->
      </svg>
    </div>
    <h3 class="phrc-h">{headerTitle}</h3>
    <p class="phrc-sub">{headerSubtitle}</p>
  </div>

  <!-- Body -->
  <div class="phrc-body">
    <p class="phrc-amt">{currencySymbol}{amount}</p>
    <p class="phrc-cur">{CURRENCY_CODE}</p>

    <div class="phrc-rows">
      <div class="phrc-row">
        <span class="phrc-lbl">Order ID</span>
        <span class="phrc-val">
          <!-- Sandbox badge (if sandbox mode) -->
          <span class="phrc-sandbox">
            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                 stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
              <path d="M12 9v4"/>
              <path d="M10.363 3.591l-8.106 13.534a1.914 1.914 0 0 0 1.636 2.871h16.214a1.914 1.914 0 0 0 1.636-2.87L13.637 3.59a1.914 1.914 0 0 0-3.274 0z"/>
              <path d="M12 17h.01"/>
            </svg>
            Sandbox
          </span>
          #{orderId}
        </span>
      </div>
      <div class="phrc-row">
        <span class="phrc-lbl">Date</span>
        <span class="phrc-val">{formattedDate}</span>
      </div>
      <div class="phrc-row">
        <span class="phrc-lbl">Payment Method</span>
        <span class="phrc-val">Paymenthood</span>
      </div>
    </div>

    <!-- Status badge -->
    <div class="phrc-badge">
      <span class="phrc-dot"></span>
      {badgeText}
    </div>

    <!-- "Continue Payment" button — only for non-confirmed states when redirectUrl is available -->
    <!-- e.g. if the buyer returned early or payment is still pending -->
    <a href="{redirectUrl}" class="phrc-continue">
      <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
           stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
        <path d="M5 12h14"/><path d="m12 5 7 7-7 7"/>
      </svg>
      Continue Payment
    </a>
  </div>
</div>
```

**Header state values:**

| State | `headerTitle` | `headerSub` | Icon path |
|-------|---------------|-------------|-----------|
| Captured | `Payment Confirmed` | `Your payment has been successfully processed` | `<polyline points="20 6 9 17 4 12"/>` |
| Failed | `Payment Failed` | `Your payment could not be processed` | `<circle cx="12" cy="12" r="10"/><line x1="15" y1="9" x2="9" y2="15"/><line x1="9" y1="9" x2="15" y2="15"/>` |
| Pending | `Payment Processing` | `Your payment is being processed` | `<circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/>` |

**Badge values:**

| State | `badgeText` | `badgeBg` CSS | `dotColor` CSS |
|-------|-------------|---------------|----------------|
| Captured | `Captured` | `background:#059669` | `#34d399` |
| Failed | `Failed` | `background:#dc2626` | `#fca5a5` |
| Pending | `Processing` | `background:#2563eb` | `#93c5fd` |

**Continue Payment button logic:**
- Only show when payment is NOT confirmed (`$isConfirmed === false`)
- Only show when a valid `redirectUrl` is available (fetched from API or stored)
- If state is "captured", hide the button entirely

---

### 10.3 Result Card CSS

```css
.phrc {
    max-width: 560px;
    margin: 0 auto;
    font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
    background: #fff;
    border-radius: 24px;
    border: 1.5px solid #e2e8f0;
    overflow: hidden;
    text-align: center;
}
.phrc-top {
    padding: 40px 32px 28px;
    /* gradient set dynamically per state — see table above */
    background: linear-gradient(135deg, var(--phrc-grad-from) 0%, var(--phrc-grad-to) 100%);
}
.phrc-check {
    width: 64px; height: 64px;
    background: rgba(255,255,255,.15);
    border: 2px solid rgba(255,255,255,.3);
    border-radius: 50%;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    margin-bottom: 16px;
    backdrop-filter: blur(4px);
}
.phrc-check svg { width: 32px; height: 32px; stroke: #fff; fill: none; }
.phrc-h { font-size: 22px; font-weight: 700; color: #fff; margin: 0; letter-spacing: -.3px; }
.phrc-sub { font-size: 15px; color: rgba(255,255,255,.7); margin: 8px 0 0; font-weight: 400; }
.phrc-body { padding: 32px 32px 28px; }
.phrc-amt { font-size: 38px; font-weight: 800; color: #111827; margin: 0 0 4px; letter-spacing: -.5px; }
.phrc-cur { font-size: 13px; color: #6b7280; text-transform: uppercase; letter-spacing: 1px; font-weight: 600; margin-bottom: 24px; }
.phrc-rows { border-top: 1px solid #f1f5f9; padding-top: 20px; }
.phrc-row { display: flex; justify-content: space-between; align-items: center; padding: 12px 0; border-bottom: 1px solid #f8fafc; }
.phrc-row:last-child { border-bottom: none; }
.phrc-lbl { font-size: 14px; color: #94a3b8; font-weight: 500; }
.phrc-val { font-size: 15px; color: #1e293b; font-weight: 600; }
.phrc-badge {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    margin-top: 20px;
    /* background set dynamically per state */
    color: #fff;
    font-size: 14px;
    font-weight: 600;
    padding: 10px 20px;
    border-radius: 20px;
}
.phrc-dot {
    width: 8px; height: 8px;
    /* background set dynamically per state */
    border-radius: 50%;
    animation: phrc-p 2s infinite;
}
@keyframes phrc-p { 0%,100% { opacity: 1; } 50% { opacity: .3; } }
.phrc-continue {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    margin-top: 20px;
    padding: 14px 28px;
    border-radius: 14px;
    background: linear-gradient(135deg, #1d4ed8 0%, #0f172a 100%);
    color: #fff;
    font-size: 15px;
    font-weight: 700;
    text-decoration: none;
    letter-spacing: -.01em;
    transition: opacity .15s, transform .1s;
}
.phrc-continue:hover { opacity: .92; transform: translateY(-1px); }
.phrc-sandbox {
    display: inline-flex;
    align-items: center;
    gap: 4px;
    margin-right: 6px;
    padding: 4px 10px;
    border-radius: 6px;
    background: rgba(251, 191, 36, .15);
    border: 1px solid rgba(251, 191, 36, .4);
    color: #b45309;
    font-size: 11px;
    font-weight: 700;
    letter-spacing: .04em;
    text-transform: uppercase;
}
.phrc-sandbox svg { width: 12px; height: 12px; flex-shrink: 0; }
```

> **Note:** In production, this CSS is injected inline as a `<style>` tag within the card HTML (not a separate file), since the result page HTML is rendered from the backend as a single block.

---

### 10.4 Service Unavailable Card (AppInactiveException)

When the hosted payment API returns `AppInactiveException` (see [Section 11.1](#111-appinactiveexception-http-400)), redirect the buyer to the result page with a query parameter like `?ph_error=inactive`. On the result page, detect this parameter and render a red "Service Unavailable" card instead of the normal confirmation card.

**Detection:**
```php
$phError = $request->getQuery('ph_error', '');
if ($phError === 'inactive') {
    // Render service-unavailable card instead of normal confirmation
    return buildServiceUnavailableCard();
}
```

**Full HTML:**
```html
<style>
.phrc-unavail {
    max-width: 560px;
    margin: 0 auto;
    font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
    background: #fff;
    border-radius: 24px;
    border: 1.5px solid #e2e8f0;
    overflow: hidden;
    text-align: center;
}
.phrc-unavail-top {
    padding: 40px 32px 28px;
    background: linear-gradient(135deg, #7f1d1d 0%, #991b1b 100%);
}
.phrc-unavail-icon {
    width: 64px; height: 64px;
    background: rgba(255,255,255,.15);
    border: 2px solid rgba(255,255,255,.3);
    border-radius: 50%;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    margin-bottom: 16px;
    backdrop-filter: blur(4px);
}
.phrc-unavail-icon svg { width: 32px; height: 32px; stroke: #fff; fill: none; }
.phrc-unavail h3 { font-size: 22px; font-weight: 700; color: #fff; margin: 0; letter-spacing: -.3px; }
.phrc-unavail .phrc-unavail-sub { font-size: 15px; color: rgba(255,255,255,.7); margin: 8px 0 0; font-weight: 400; }
.phrc-unavail-body { padding: 32px 32px 28px; }
.phrc-unavail-msg { font-size: 16px; color: #1e293b; font-weight: 500; line-height: 1.6; margin: 0 0 16px; }
.phrc-unavail-hint { font-size: 14px; color: #64748b; margin: 0; }
</style>

<div class="phrc-unavail">
  <div class="phrc-unavail-top">
    <div class="phrc-unavail-icon">
      <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24"
           stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
        <circle cx="12" cy="12" r="10"/>
        <line x1="12" y1="8" x2="12" y2="12"/>
        <line x1="12" y1="16" x2="12.01" y2="16"/>
      </svg>
    </div>
    <h3>Service Unavailable</h3>
    <p class="phrc-unavail-sub">Payment service is temporarily offline</p>
  </div>
  <div class="phrc-unavail-body">
    <p class="phrc-unavail-msg">
      Payment service is temporarily unavailable.<br>
      Please contact the store administrator.
    </p>
    <p class="phrc-unavail-hint">We apologize for the inconvenience. Please try again later.</p>
  </div>
</div>
```

---

## 11. Error Handling — API Exceptions

### 11.1 AppInactiveException (HTTP 400)

When the app's license has expired or the app has been deactivated, the hosted-page API returns:

```http
HTTP/1.1 400 Bad Request
Content-Type: application/json

{
  "TypeName": "AppInactiveException",
  "TypeFullName": "PaymentHood.Exceptions.AppInactiveException",
  "Message": "App is not active.",
  "Data": {}
}
```

**Handling flow:**

```php
$response = $httpClient->post($hostedPageUrl, $payload, $headers);

if ($response->code === 400) {
    $errorBody = json_decode((string) $response->body, true);

    // Check for AppInactiveException FIRST
    if (is_array($errorBody) && ($errorBody['TypeName'] ?? '') === 'AppInactiveException') {
        $this->log("Order #{$orderId} — App is inactive (license expired).", 'WARNING');
        return 'APP_INACTIVE'; // sentinel value
    }

    // Otherwise try to recover existing payment session
    $existingUrl = $this->fetchExistingPaymentRedirectUrl($appId, $token, $orderId);
    if ($existingUrl !== null) {
        return $existingUrl;
    }
}
```

**What to do with `APP_INACTIVE` sentinel:**
- In your payment AJAX handler or payment rendering method, detect the sentinel value
- Redirect the buyer to the result/response page with `?ph_error=inactive`
- On the result page, detect `ph_error=inactive` and render the "Service Unavailable" card ([Section 10.4](#104-service-unavailable-card-appinactiveexception))

```php
if ($redirectUrl === 'APP_INACTIVE') {
    $resultUrl = $baseUrl . 'payment/result?ph_error=inactive';
    header('Location: ' . $resultUrl);
    exit;
}
```

---

### 11.2 Payment Already Used (HTTP 400)

When a hosted payment has already been created for this order (duplicate request), the API returns HTTP 400 with a generic error. The recovery strategy is to look up the existing payment by reference ID:

```php
function fetchExistingPaymentRedirectUrl(string $appId, string $token, int $orderId): ?string
{
    $url = PAYMENT_API_URL . "/api/apps/{$appId}/payments/referenceId:{$orderId}";

    $response = $httpClient->get($url, [
        'Authorization' => "Bearer {$token}",
        'Content-Type'  => 'application/json',
    ]);

    if ($response->code !== 200) {
        return null;
    }

    $data = json_decode((string) $response->body, true);
    $state = strtolower($data['paymentState'] ?? '');
    $redirectUrl = $data['redirectUrl'] ?? null;

    // Only reuse if the payment is still in "Created" state (not yet used)
    if ($state === 'created' && !empty($redirectUrl)) {
        return $redirectUrl;
    }

    return null;
}
```

**Sentinel values returned by the payment creation function:**

| Return value | Meaning | Action |
|--------------|---------|--------|
| `'APP_INACTIVE'` | App license expired | Redirect to result page with `?ph_error=inactive` |
| Valid URL string | Hosted page URL (new or recovered) | Redirect buyer to Paymenthood checkout |
| `null` or empty | Unrecoverable error | Show disabled button with error alert |

---

### 11.3 Empty Checkout Methods

When `GET /api/apps/{appId}/payment-profiles/payment-checkout-methods` returns an empty array `[]`, it means no payment methods are configured or available for this app.

**Handling:**
- Do NOT show the "Continue to Pay" button
- Render the payment card in "unavailable" state (see [Section 8.9](#89-service-unavailable-state-empty-checkout-methods))
- Log a warning for administrators

```php
$methods = $this->fetchCheckoutMethods($appId, $token);

if (empty($methods)) {
    $this->log("Order #{$orderId} — No checkout methods available.", 'WARNING');
    // Render simplified card with unavailable message (no pay button)
}
```

---

## 12. Amount Calculation

When calculating the total to send to the hosted-page API, apply the store's currency exchange rate and round to 2 decimal places:

```php
$exchangeRate = max(1.0, (float) $order->currency_exchange_rate);

// Sum line items
$itemsTotal = 0.0;
foreach ($order->items as $item) {
    $itemsTotal += round((float) $item->unit_price_excl_tax * $exchangeRate, 2)
                 * (int) $item->quantity;
}

// Prefer explicit order brutto total if available
$bruttoTotal = (float) $order->total_incl_tax_in_currency;
$finalAmount = $bruttoTotal > 0
    ? round($bruttoTotal, 2)
    : round($itemsTotal, 2);
```

**For the `customerOrder.amount` breakdown:**
```php
$discount = 0.0;
$shipping = 0.0;
$tax      = 0.0;

foreach ($order->totals as $row) {
    $type = strtolower($row->type);
    $val  = round((float) ($row->amount_in_currency ?: $row->amount * $exchangeRate), 2);

    if (str_contains($type, 'shipping'))                 { $shipping += $val; }
    elseif (str_contains($type, 'discount')
         || str_contains($type, 'coupon'))               { $discount += abs($val); }
    elseif (str_contains($type, 'tax'))                  { $tax      += $val; }
}
```

---

## 13. Hosted Payment Request — Full Payload Reference

```json
{
  "referenceId":                  "string — your order ID",
  "amount":                       99.99,
  "currency":                     "USD",
  "autoCapture":                  true,
  "showPayRecurringInCheckout":   false,
  "webhookUrl":                   "https://your-store.com/payment/webhook/paymenthood",
  "returnUrl":                    "https://your-store.com/payment/return/paymenthood",

  "customerOrder": {
    "customer": {
      "customerId":         "string — your user/guest ID (generate UUID for guests)",
      "accountCreatedTime": null,
      "firstName":          "string",
      "lastName":           "string",
      "email":              "string",
      "phoneNumber":        "string",
      "mobileNumber":       "string",
      "address": {
        "streetAddressLine1": "string",
        "streetAddressLine2": "string",
        "zipCode":            "string",
        "city":               "string",
        "state":              "string",
        "country":            "string — full country name",
        "countryCode":        "string — ISO 3166-1 alpha-2"
      }
    },

    "orderId":     "string — your order ID",
    "description": "string — e.g. Order #1234",
    "customId":    null,

    "amount": {
      "total":            99.99,
      "handling":         0,
      "insurance":        0,
      "discount":         5.00,
      "shipping":         8.00,
      "shippingDiscount": 0,
      "totalTax":         9.50
    },

    "items": [
      {
        "name":        "string — product name",
        "description": "string",
        "amount":      87.49,
        "quantity":    1,
        "tax":         0,
        "sku":         "string — product SKU or slug",
        "category":    "PhysicalGoods"
      }
    ]
  }
}
```

**Guest customer ID:** Generate a RFC 4122 v4 UUID when no user ID is available:

```php
function generateUuid(): string {
    $data    = random_bytes(16);
    $data[6] = chr(ord($data[6]) & 0x0f | 0x40);
    $data[8] = chr(ord($data[8]) & 0x3f | 0x80);
    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
}
```

---

## 14. Provider Icon Handling

### Inline SVG icons (server-side)

To avoid CORS issues and mixed-content warnings, fetch SVG icons on the server and embed them as base64 data URIs:

```php
function inlineSvgIcon(string $iconUri): string {
    // Only process .svg URLs; return others as-is
    if ($iconUri === '' || stripos($iconUri, '.svg') === false) {
        return $iconUri;
    }

    // Already inlined
    if (str_starts_with($iconUri, 'data:image/')) {
        return $iconUri;
    }

    // Use your HTTP client; file_get_contents shown for simplicity
    $svgRaw = @file_get_contents($iconUri);

    if ($svgRaw === false) {
        return $iconUri; // fallback to URL on error
    }

    // Strip optional <?xml ...?> declaration
    $svg = ltrim(preg_replace('/^\s*<\?xml[^?]*\?>/i', '', $svgRaw));

    if (stripos($svg, '<svg') !== 0) {
        return $iconUri; // not a valid SVG
    }

    return 'data:image/svg+xml;base64,' . base64_encode($svg);
}
```

### Security validation before rendering icons

```javascript
// Only allow https:// or data: URIs — never allow relative or javascript: URIs
function isSafeIconUrl(url) {
    return typeof url === 'string'
        && (url.indexOf('https://') === 0 || url.indexOf('data:image/') === 0);
}
```

---

## 15. HMAC Signature Utility

Available for any additional signature-based verification needs:

```php
/**
 * Build a canonical HMAC-SHA256 signature.
 * Sort keys alphabetically, join values with '|', then HMAC with SHA-256.
 */
function buildSignature(array $data, string $secretKey): string {
    ksort($data);
    $plain = implode('|', array_values($data));
    return hash_hmac('sha256', $plain, $secretKey);
}

/**
 * Constant-time comparison to prevent timing attacks.
 */
function verifySignature(array $data, string $receivedSig, string $secretKey): bool {
    $expected = buildSignature($data, $secretKey);
    return hash_equals($expected, $receivedSig);
}
```

> The current webhook authentication uses a **Bearer token** (not HMAC). The above utilities are provided for any custom verification you may add.

---

## 16. Security Checklist

| Concern | Required implementation |
|---------|------------------------|
| Credentials never exposed | Store all tokens and app IDs as hidden/server-only fields — never render in visible HTML |
| CSRF on OAuth callback | Verify a platform CSRF token before processing `licenseId` + `authorizationCode` from GET params |
| Webhook Bearer validation | Use `hash_equals()` (constant-time) to compare the stored secret against the received Bearer token |
| Icon URL injection | Validate every icon URL: must start with `https://` or `data:image/` — reject all others |
| HTML output escaping | Run all values from external sources through `htmlspecialchars($val, ENT_QUOTES, 'UTF-8')` before output |
| JS redirect safety | Use `htmlspecialchars` for HTML attributes and `json_encode` for inline JS values |
| SVG SSRF | Only fetch SVG icons from the Paymenthood CDN domain; do not fetch arbitrary URLs |
| Private network detection | Check `isLocalhostUrl()` against all RFC-1918 ranges and loopback before showing webhook warning |
| SQL injection | Use parameterised queries / prepared statements for all database operations |
| Timing attacks | Always use `hash_equals()` for secret comparisons, never `===` or `==` |

---

## 17. Admin Area vs. Frontend — Separation of Concerns

| Concern | Admin only | Frontend only | Both |
|---------|:-:|:-:|:-:|
| OAuth connect flow | ✓ | | |
| License API call (`GET /api/licenses/`) | ✓ | | |
| Credential storage / read | ✓ | | |
| Webhook secret registration (`PATCH /api/apps/`) | ✓ | | |
| Gateway status cards | ✓ | | |
| Providers grid (all providers) | ✓ | | |
| Log viewer | ✓ | | |
| Create hosted payment (`POST /payments/hosted-page`) | | ✓ | |
| Render payment card HTML/CSS | | ✓ | |
| Checkout icon strip JS injection | | ✓ | |
| Localhost warning banner | | ✓ | |
| Return / cancel URL handler | | ✓ | |
| Webhook / IPN handler | | ✓ | |
| Fetch checkout methods (AJAX) | | | ✓ |
| `appId` / `token` credential read | | | ✓ |

**Key rule:** No credential (`appId`, `token`, `webhookSecret`) should ever appear in a response to the buyer's browser. The checkout methods AJAX endpoint returns only non-sensitive icon/UI data — it must not leak tokens.

---

## 18. Language Strings Reference

Translate these strings for any locale:

| Key | Default English value |
|-----|-----------------------|
| `CONNECT` | Connect to Paymenthood |
| `RECONNECT` | Reconnect |
| `STATUS_CONNECTED` | Your Paymenthood account is connected. |
| `STATUS_NOT_CONNECTED` | Not connected. |
| `MODE_SANDBOX` | Sandbox |
| `MODE_LIVE` | Live |
| `SETUP_REQUIRED_TITLE` | Action required: connect your Paymenthood account |
| `SETUP_REQUIRED_DESC` | This plugin is not connected yet. Click the button below to sign in to your Paymenthood account and grant access. |
| `ACTIVATION_SUCCESS` | Paymenthood connected successfully. |
| `ACTIVATION_CSRF_ERROR` | Activation failed: security token mismatch. Please try again. |
| `ACTIVATION_MISSING_CODE` | Activation failed: no authorisation code received. |
| `ACTIVATION_API_ERROR` | Activation failed: could not reach the Paymenthood API. |
| `ACTIVATION_INVALID_RESPONSE` | Activation failed: unexpected response from Paymenthood API. |
| `ACTIVATION_SAVE_ERROR` | Activation failed: could not save credentials. |
| `GATEWAYS_MANAGE` | Manage Gateways |
| `GATEWAYS_SETUP` | Complete Setup |
| `GATEWAYS_NOT_CONNECTED` | Not connected |
| `SANDBOX_LABEL` | Sandbox Mode |
| `SANDBOX_DESC` | Enable test mode. Sandbox credentials are used when enabled. |
| `SUPPORTED_GATEWAYS_LABEL` | Supported Gateways |
| `SUPPORTED_GATEWAYS_EMPTY` | No supported gateways are connected yet. |
| `STATUS_SUCCESS_LABEL` | Order Status — Success |
| `STATUS_PENDING_LABEL` | Order Status — Pending |
| `STATUS_FAILED_LABEL` | Order Status — Failed |
| `STATUS_CANCELLED_LABEL` | Order Status — Cancelled |
| `CONTINUE_TO_PAY` | Continue to pay |
| `REDIRECT_TO_PAYMENTHOOD` | You will be redirected to Paymenthood in order to perform and complete your payment securely. |
| `POS_NOTICE` | Use the Paymenthood terminal to collect payment for this order. |
| `LOG_LABEL` | Debug Log |
| `SERVICE_UNAVAILABLE_TITLE` | Service Unavailable |
| `SERVICE_UNAVAILABLE_SUB` | Payment service is temporarily offline |
| `SERVICE_UNAVAILABLE_MSG` | Payment service is temporarily unavailable. Please contact the store administrator. |
| `SERVICE_UNAVAILABLE_HINT` | We apologize for the inconvenience. Please try again later. |
| `EMPTY_METHODS_MSG` | Payment service is temporarily unavailable. Please try again later. |
| `PAYMENT_CONFIRMED_TITLE` | Payment Confirmed |
| `PAYMENT_CONFIRMED_SUB` | Your payment has been successfully processed |
| `PAYMENT_FAILED_TITLE` | Payment Failed |
| `PAYMENT_FAILED_SUB` | Your payment could not be processed |
| `PAYMENT_PROCESSING_TITLE` | Payment Processing |
| `PAYMENT_PROCESSING_SUB` | Your payment is being processed |
| `BADGE_CAPTURED` | Captured |
| `BADGE_FAILED` | Failed |
| `BADGE_PROCESSING` | Processing |
| `CONTINUE_PAYMENT` | Continue Payment |
| `SANDBOX_BADGE` | Sandbox |

---

## 19. Integration Checklist for Any Platform

Work through this list when building a new Paymenthood integration on any platform:

### Admin (back-end)

- [ ] Create a settings/configuration page for the payment module
- [ ] Add all required credential fields as **hidden** server-side storage (never visible inputs)
- [ ] Add sandbox/live mode toggle
- [ ] Build `$setupUrl` using `PANEL_URL + /auth/signin?returnUrl=...&grantAuthorization=true`
- [ ] Detect `licenseId` + `authorizationCode` in GET params on settings page load
- [ ] Guard re-activation: skip API call if `licenseId` already matches stored value
- [ ] Call `GET /api/licenses/{licenseId}` with `authorizationCode` as Bearer token
- [ ] Parse sandbox + live credentials from response array
- [ ] Generate 64-char hex `webhookSecret` for each environment (once, never overwrite)
- [ ] Persist all credentials securely
- [ ] Call `PATCH /api/apps/{appId}` to register webhook Bearer secret (both environments)
- [ ] Render OAuth connect card (disconnected state)
- [ ] Render sandbox + live gateway status cards (connected state)
- [ ] Check `isConnectFirstGateway` via `GET /api/apps/{appId}` for setup-complete status
- [ ] Render providers grid from `GET /api/apps/providers` (cache 24h)
- [ ] Inline SVG icons as base64 data URIs
- [ ] Implement CSRF protection on the activation callback endpoint

### Frontend (buyer-facing)

- [ ] On checkout page load: look up Paymenthood payment method DB ID, inject icon strip JS
- [ ] Implement lightweight AJAX endpoint that proxies checkout methods JSON (no CSRF, no tokens exposed to browser)
- [ ] In payment render step: load active credentials, call `POST /api/apps/{appId}/payments/hosted-page`
- [ ] Handle `AppInactiveException` (HTTP 400) — return `'APP_INACTIVE'` sentinel
- [ ] Handle "payment already used" (HTTP 400) — try `GET /payments/referenceId:{orderId}` to recover existing `redirectUrl`
- [ ] Handle empty checkout methods — render "unavailable" card without pay button
- [ ] Detect localhost/private IP and show warning banner
- [ ] Render payment card HTML with all provider tiles
- [ ] Embed logo as base64 in payment card header
- [ ] Display sandbox badge inline with Order ID when sandbox mode is active
- [ ] Render CTA button as `<a href="{redirectUrl}">` or disabled `<button>` on unrecoverable API failure
- [ ] Implement return URL handler:
  - [ ] Query `GET /api/apps/{appId}/payments/referenceId:{orderId}` for actual payment state
  - [ ] Render confirmation card with correct state (captured/failed/pending)
  - [ ] Include sandbox badge in result card when sandbox mode
  - [ ] Show "Continue Payment" button for non-confirmed states with available `redirectUrl`
- [ ] Implement `?ph_error=inactive` detection on result page → render "Service Unavailable" card
- [ ] Implement cancel URL handler (restore cart, show message)
- [ ] Implement webhook / IPN endpoint:
  - [ ] Validate `Authorization: Bearer {secret}` using `hash_equals()`
  - [ ] Parse `paymentState` and `referenceId` from JSON body
  - [ ] Map payment state to platform order status
  - [ ] Update order status in your database
  - [ ] Respond `HTTP 200` + `{"received":true}`

---

*End of Integration Guide*
