# Migration Guide: Upgrading to v2.1.0 (`ebanx-js`)

## Why this upgrade is required

Version `2.1.0` replaces the legacy `lib-js` 1.5.2 script (`//js.ebanx.com/ebanx-1.5.2.min.js`) with the current `ebanx-js` SDK (`https://ebanx-js.ebanx.com/latest/dist/ebanx.min.js`).

Upgrading is required for all merchants using the WooCommerce EBANX plugin because:
- **Castle protection on `/ws/token`:** Requests without a Castle token are blocked as part of anti-card-testing enforcement. `ebanx-js` generates and attaches the Castle request token automatically.
- **Mastercard 2-series BINs:** Legacy `lib-js` 1.5.2 rejected Mastercard 2-series card numbers (`2221`–`2720`). `ebanx-js` resolves card brands via the current API and accepts 2-series BINs.
- **Country-specific checkout fields:** Simply swapping the script file without updating the plugin breaks country field toggling (showing document fields for all countries at once). Version `2.1.0` updates the checkout scripts so only the payer's selected country fields are rendered.

## Upgrade steps

1. **Back up your store** (database and `wp-content/plugins/woocommerce-gateway-ebanx`).
2. **Test in a staging/sandbox environment first.**
3. **Update the plugin to `2.1.0`** via one of:
   - WordPress Admin → **Plugins** → update **EBANX Payment Gateway for WooCommerce**.
   - GitHub Releases → download `woocommerce-gateway-ebanx.zip` for `v2.1.0` and upload it in WordPress Admin → **Plugins → Add New → Upload Plugin**.
4. **Clear all caches** after updating:
   - WordPress caching / minification / JS bundling plugins (e.g. WP Rocket, Autoptimize, W3 Total Cache).
   - CDN / reverse-proxy caches (e.g. Cloudflare) so browsers fetch the updated `checkout-fields.js`, `credit-card.js`, and `debit-card.js`.
5. **Update Content-Security-Policy (CSP) headers**, if your store enforces a strict CSP:
   - Allow `https://ebanx-js.ebanx.com` in `script-src` (in addition to EBANX API endpoints).

## Notes for customized checkouts

No plugin setting changes are required for standard installations. If your theme or a custom plugin directly referenced legacy `lib-js` globals, note that `ebanx-js` removes them:

| Legacy `lib-js` 1.5.2 (removed) | Current `ebanx-js` (`v2.1.0`) |
|---|---|
| `EBANX.config.setMode(...)` / `setPublishableKey(...)` / `setCountry(...)` | `EBANX.prepareCastle({ mode })` and `EBANX.init({ publicIntegrationKey, country, mode })` |
| `EBANX.card.createToken(...)` | `EBANX.cardTokenizer.tokenize({ card, countryCode, paymentTypeCode })` |
| `EBANX.deviceFingerprint.setup(cb)` | `EBANX.deviceFingerprint.getSession()` |
| `EBANX.errors` | Removed; checkout scripts map `BP-DR-*` error codes locally |

## Sandbox validation checklist

Before deploying `2.1.0` to production, verify the following on your sandbox checkout with browser DevTools open:

1. **SDK loaded:** Network tab loads `https://ebanx-js.ebanx.com/latest/dist/ebanx.min.js` (HTTP `200`) and does **not** request `js.ebanx.com/ebanx-1.5.2.min.js`. Console has no JavaScript errors.
2. **Country fields:** Selecting Brazil shows only Brazil's CPF/CNPJ fields; switching to another supported country (e.g. Mexico, Colombia) hides Brazil's fields and shows only that country's fields.
3. **Castle token on tokenization:** Submitting a test card sends `POST /ws/token` containing a non-empty `castle_request_token` in the request payload and returns `status: "SUCCESS"`.
4. **Mastercard 2-series:** A sandbox Mastercard 2-series test card (e.g. `2223...`) tokenizes with `payment_type_code: "mastercard"` and completes checkout.
5. **Invalid card error handling:** Entering an invalid CVV or card number displays a localized error message and re-enables the checkout form.

## Rollback

If an issue occurs during rollout, restore the previous `woocommerce-gateway-ebanx` plugin folder (`2.0.5`) from your backup and clear JS/CDN caches. Note that rolling back removes Castle token support on `/ws/token`.
