# Verification Stack Design — `woocommerce-gateway-ebanx`

**Status:** Proposal (updated per review feedback — ready for sign-off before implementation)  
**Context:** Agreed as a follow-up to P1 ([#893](https://github.com/ebanx/woocommerce-gateway-ebanx/pull/893)–[#895](https://github.com/ebanx/woocommerce-gateway-ebanx/pull/895)) and P2 ([#897](https://github.com/ebanx/woocommerce-gateway-ebanx/pull/897), [#898](https://github.com/ebanx/woocommerce-gateway-ebanx/pull/898), [#900](https://github.com/ebanx/woocommerce-gateway-ebanx/pull/900)). This document maps the plugin's registered gateways, entrypoints, and admin/storage boundaries to a pragmatic four-layer verification stack, keeping every assertion at the cheapest layer that proves its contract.

---

## 1. Current State & Gaps

| Area | Current State in Repo | Gap |
|---|---|---|
| **CI workflows** | No `.github/workflows/` (only Wiz SAST/IaC/Vuln and Devin Review run on PRs). | No automated PHP runtime/syntax matrix, unit, integration, or browser checks on PRs. |
| **PHP unit tests** | `tests/unit/` has 2 legacy PHPUnit tests (`EbanxHelperTest.php`, `PaymentAdapterTest.php`) with `10up/wp_mock`. | Does not cover database allowlists, notice sanitization, Payment by Link auth, voucher auth, refunds, or PHP 8.2–8.5 compatibility. |
| **Live WP/WC integration** | Run ad hoc via disposable local scripts during P1/P2 (documented in `docs/verification/php-compatibility-and-payment-endpoints.md`). | Not versioned, not repeatable in CI, and not guarding regressions on future PRs. |
| **Browser E2E** | `tests/woocommerce/` has 11 existing Cypress suites (`shop/{argentina,bolivia,brazil,chile,colombia,ecuador,mexico,peru}.js` + `admin/{capture,paymentByLink,refund}.js`) pinned to Cypress `3.4.1` (Node 10, 2019) with a broken `git://github.com/marak/Faker.js` dependency. | Stale tooling/dependencies prevent execution on modern Node/CI, and existing country/admin regressions need to be preserved and extended for `ebanx-js`, Castle tokenization, HPOS, and voucher headers/CSP. |

---

## 2. Feature-to-Verification Coverage Matrix

Every registered gateway or shared payment path is mapped to at least one observable business contract at the cheapest layer that proves it (`L2` unit, `L3` live WP/WC/MySQL + HTTP, `L4` browser E2E).

| Feature / Gateway Group | Registered Paths / Entrypoints | Observable Business Contract | Primary Layer |
|---|---|---|---|
| **Credit Card (BR, MX, CO, AR) & Debit Card (MX)** | `WC_EBANX_Credit_Card_{BR,MX,CO,AR}_Gateway`, `WC_EBANX_Debit_Card_Gateway`, `assets/js/{credit-card,debit-card,card-helpers,checkout-fields}.js` | Checkout submission binds `ebanx-js` token + `castle_request_token`, renders payer-country-only documentary fields, accepts Mastercard 2-series (`2221–2720`, incl. `223357`), calculates instalments, and maps EBANX `CO`/`PE`/`OP`/`CA` responses to WooCommerce order status & metadata. | **L2** (JS/adapter), **L3** (checkout + response mapping), **L4** (tokenization + DOM + double-submit) |
| **Subscription Renewal** | `WC_EBANX_Credit_Card_Gateway::scheduled_subscription_payment()` (`woocommerce_scheduled_subscription_payment` hook) | Scheduled renewal charges saved card token via Benjamin transport seam, updates renewal order status/meta on success, and leaves order failed/unmutated on gateway error. | **L3** |
| **Saved Cards & One-Click** | `WC_EBANX_My_Account`, `WC_EBANX_One_Click` (`assets/js/one-click.js`) | My Account lists/deletes saved cards safely; One-Click validates sanitized nonce, creates Order CRUD order with billing + totals, and handles payment response. | **L3** (CRUD/nonce/auth), **L4** (modal UX) |
| **Cash / Vouchers (7 gateways)** | `banking-ticket` (BR), `oxxo` (MX), `spei` (MX), `baloto` (CO), `pagoefectivo` (PE), `pagosnet` (BO), `efectivo` (AR) | Checkout submission persists voucher hash/URL via Order CRUD and moves order `on-hold`; Thank You & `?ebanx=order-received` enforce auth (`owner` / `order_key` `hash_equals` / `manage_woocommerce`), `Cache-Control: private, no-store`, `Referrer-Policy: no-referrer`, CSP, `data:` barcodes, and render cleanly on desktop + real mobile User-Agent. | **L3** (checkout + HTTP headers/auth), **L4** (7 voucher UI flows, desktop + mobile UA) |
| **Instant, Redirect & Bank Transfer (9 gateways)** | `pix` (BR), `tef` (BR), `bank-transfer` (BR), `eft` (CO), `safetypay` (PE/EC), `sencillito` (CL), `servipag` (CL), `flow-webpay` (CL), `flow-multicaja` (CL) | Actual checkout submission builds valid Benjamin payload and maps provider response (Pix QR/code, redirect URL, or bank-transfer external URL via `wp_redirect()` vs local `safe_redirect()`) + order status/meta. | **L3** (all 9 checkout + response mapping), **L4** (country smoke via upgraded Cypress) |
| **Wallets (5 gateways)** | `machpay`, `mercadopago`, `nequi`, `paypal`, `picpay` (`WC_EBANX_Wallet_Gateway` + subclasses) | Actual checkout submission invokes shared wallet payment path, persists payment hash/redirect URL via Order CRUD, and maps success/error responses cleanly. | **L3** (all 5 checkout + response mapping) |
| **Refunds** | `WC_EBANX_Gateway::process_refund()` + `WC_EBANX_Hooks` refund sync | Full/partial refund sends expected amount & hash, updates order refund metadata/notes on success, preserves order state and returns `WP_Error` on provider failure, and rejects unknown hash with zero mutations. | **L3** (success/failure, state & amounts), **L4** (`admin/refund.js`) |
| **HTTP & AJAX Endpoints** | `WC_EBANX_Api_Controller` (`order-received`, `capture-payment`, `cancel-order`, `retrieve-logs`), `WC_EBANX_Hooks`, `ebanx_update_converted_value` | Exact HTTP status (`400`/`403`/`404`/`302`/`200`), capability boundaries (`manage_woocommerce`, `hash_equals`), split-origin `safe_redirect()`, zero outbound calls & zero DB mutations on every rejected path. | **L3** (real HTTP against local WP) |
| **Admin Payment by Link** | `WC_EBANX_Payment_By_Link` + `woocommerce_process_shop_order_meta` (prio `60`) | Nonce + `can_edit_order()` (object-level `edit_shop_order`, pre-10.7 HPOS placeholder fallback, autosave/revision rejection) run before any write or EBANX call; in-request dedup; `0` `wp_postmeta` rows when HPOS sync is off. | **L3** (real `wp-admin` `POST`), **L4** (`admin/paymentByLink.js`) |
| **HPOS & Classic Storage** | `WC_EBANX_Helper::get_order_meta()`, `get_order_id_by_meta_key_and_value()`, `FeaturesUtil::declare_compatibility()` | Compatibility declared; Order CRUD writes only to `wp_wc_orders_meta` when sync is off; `meta_exists()` preserves explicit `''` over stale `postmeta`; legacy fallback restricted to `shop_order`/`shop_order_placehold` (no unrelated post shadowing). | **L3** |
| **Database Layer** | `WC_EBANX_Database` (`migrate`, `insert`, `select`, `truncate`) | Allowlisted tables/columns, parameterized `$wpdb->prepare()` without `%i` (WP `< 6.2` and `>= 6.2`), SQLi payloads treated as literals, raw SQL rejected, `0` `doing_it_wrong` notices. | **L2** (allowlist unit), **L3** (real MySQL on WP `< 6.2` and `>= 6.2`) |
| **Admin Notices, Checker & CLI Env** | `WC_EBANX_Notice`, `WC_EBANX_Checker`, `WC_EBANX_Environment` | Unsafe markup stripped while valid admin links/templates render; admin checker & plugin bootstrap emit `0` warnings with `WP_DEBUG` enabled/disabled and in CLI without `SERVER_NAME`. | **L2** (`Notice`, `Environment`), **L3** (`WP_DEBUG` on/off + CLI smoke) |

---

## 3. Pinned Compatibility Matrix (L1 & L3)

Syntax lint alone does not prove runtime compatibility. Rather than a full Cartesian product, PR CI pins **four representative boundary combinations** (exact WP, WooCommerce, PHP, and Composer versions — never floating `"latest"` tags):

| Profile | PHP | WordPress | WooCommerce | Storage Mode | Behavior Boundary Exercised |
|---|---|---|---|---|---|
| **Minimum Classic** *(or revised baseline)* | `7.3.33` | `5.5.15` | `4.5.3` | Classic CPT | Advertised plugin minimums (`php >= 7.3`, `WP >= 5.5`, `WC >= 4.5`). *(Note: if `5.5.15` / `4.5.3` proves untenable in PR 2, we will explicitly revise the advertised minimums in plugin headers/README rather than silently skipping runtime checks.)* |
| **Modern Classic (WP `< 6.2`)** | `8.0.30` | `6.1.7` | `5.7.1` | Classic CPT | WordPress `< 6.2` (`$wpdb->prepare` without `%i`), PHP 8.0 runtime, classic `wp_posts`/`wp_postmeta` flows. |
| **Pre-10.7 HPOS (sync OFF)** | `8.2.28` | `6.6.2` | `9.6.2` | HPOS (`sync = no`) | HPOS without WooCommerce 10.7's `HposOrderCapabilityHelper` (verifies `shop_order_placehold` edit capability fallback in `can_edit_order()`), PHP 8.2 dynamic-property `E_DEPRECATED`. |
| **Current HPOS (sync OFF)** | `8.5.8` | `7.2.0` | `11.4.1` | HPOS (`sync = no`) | Current WordPress/WooCommerce HPOS (`HposOrderCapabilityHelper` active), PHP 8.5 `E_ALL` warnings/deprecations. |

*L1 additionally runs `php -l` and the static dynamic-property AST scan across PHP `7.3.33`, `8.0.30`, `8.2.28`, `8.4.29`, and `8.5.8`, plus ESLint on `assets/js/`.*

---

## 4. Mock Boundary & Fail-Closed Network Guard

Because `ebanx/benjamin` (`1.29.0`) declares `ext-curl` and makes outbound requests directly through cURL (bypassing WordPress's `WP_Http`), a `pre_http_request` filter alone **does not** guarantee that all external traffic was intercepted.

In **L3** and **L4** PR CI:
1. **SDK transport seam:** Stub EBANX API calls at the actual Benjamin HTTP transport seam (pointing Benjamin's HTTP client/base endpoint at a deterministic local loopback stub server on `127.0.0.1` serving sanitized JSON/HTML fixtures) **in addition to** intercepting `WP_Http` (`pre_http_request`) for WordPress-initiated calls.
2. **Fail-closed external-network guard:** Enforce network isolation in the CI test runner (e.g., container/namespace with no external egress or loopback-only DNS/proxy) so any unmocked outbound cURL or `WP_Http` request fails the test immediately.
3. **Negative-path assertions:** Every rejected authorization, nonce, validation, or lookup test must explicitly assert **zero outbound requests recorded by the local stub** and **zero database/order state mutations**.

---

## 5. Four-Layer Architecture & Phased Rollout

| Layer | Scope | Tooling | Trigger & Target Budget |
|---|---|---|---|
| **L1 — Static & Syntax Matrix** | `php -l` across pinned PHP `7.3–8.5`, dynamic-property AST scan, ESLint on `assets/js/`. | GitHub Actions | Every PR (~30s) |
| **L2 — Fast Unit (PHP + JS)** | PHPUnit (`composer test`) + `node --test` (`assets/js/card-helpers.js`). | GitHub Actions | Every PR (~15s) |
| **L3 — Live WP/WC Integration + HTTP** | Pinned 4-profile matrix above, real MySQL + local WP HTTP server, Benjamin transport stub + fail-closed egress guard, `E_ALL` zero-warning gate. | Versioned harness in `tests/integration/` + GitHub Actions | Every PR (~2–4 min) |
| **L4 — Browser E2E (Upgraded Cypress)** | Upgrade existing `tests/woocommerce/` Cypress suite (modern Cypress + `@faker-js/faker`), preserve all 11 existing country/admin regressions (`shop/*.js`, `admin/{capture,paymentByLink,refund}.js`), and extend for `ebanx-js` + `castle_request_token` + `223357` + 7 voucher flows (desktop & real mobile UA). *Only evaluate Playwright if the Cypress upgrade hits a documented concrete blocker; do not delete legacy regressions until coverage is preserved.* | Upgraded Cypress against local WP/WC + local EBANX stub | PRs touching `assets/js/`, `templates/`, `gateways/`, `controllers/` (~3–5 min) |

### Verification Evidence & Sandbox Policy
- **Evidence recorded per run:** Every CI job and PR verification summary records the **exact tested commit SHA**, **pinned PHP/WP/WC/HPOS versions**, **explicit pass/fail assertion counts**, and **job duration**.
- **Mocked E2E ≠ live provider handoff:** Mocked browser E2E verifies plugin DOM, JS, HTTP, and WooCommerce contracts; it does not substitute for live EBANX API handoff validation.
- **Manual release-gated Sandbox smoke:** Keep live EBANX Sandbox smoke tests **manual / release-gated** (no scheduled CI jobs and no new CI sandbox credentials until the fixture-based L1–L4 stack is proven reliable).

### Phased Implementation Slices
1. **PR 1 — L1 + L2 Foundation (`.github/workflows/ci.yml`, `tests/unit/`):**
   - Pinned PHP `7.3–8.5` syntax + dynamic-property AST + JS lint workflow.
   - Modernized PHPUnit unit tests + `node --test` suite for `assets/js/card-helpers.js`.
2. **PR 2 — L3 Live WP/WC Integration + HTTP Harness (`tests/integration/`):**
   - Pinned 4-profile matrix (`Minimum Classic`, `WP 6.1.7 Classic`, `Pre-10.7 HPOS`, `Current HPOS`), Benjamin loopback transport stub + fail-closed egress guard, full gateway checkout/response coverage (cards, subscriptions, vouchers, instant/redirect/bank transfer, wallets, refunds), HTTP/AJAX endpoints, Payment by Link, `WP_DEBUG` on/off, and CLI smoke.
3. **PR 3 — L4 Cypress Upgrade & Targeted Browser Coverage (`tests/woocommerce/`):**
   - Upgrade Cypress `3.4.1` and dependencies, restore and run all 11 existing country/admin specs against the local WP/WC + stub stack, and add coverage for `ebanx-js` + `castle_request_token` + Mastercard `223357` + 7 voucher flows (desktop + real mobile User-Agent).

---

## 6. Decisions Recorded from Review

- **Pre-10.7 HPOS profile:** Included as a pinned L3 job (`WC 9.6.2`, sync off) to exercise the placeholder-post capability boundary.
- **Sandbox smoke:** Manual / release-gated initially; no scheduled jobs or CI credentials until fixture-based CI is reliable.
- **Browser E2E framework:** Upgrade existing Cypress (`tests/woocommerce/`) first to align with Tectonics and preserve the 11 existing country/admin regressions; only consider Playwright if the upgrade hits a documented concrete blocker.
