# Verification Stack Design — `woocommerce-gateway-ebanx`

**Status:** Proposal (for alignment before implementation)  
**Context:** Agreed as a follow-up to P1 ([#893](https://github.com/ebanx/woocommerce-gateway-ebanx/pull/893)–[#895](https://github.com/ebanx/woocommerce-gateway-ebanx/pull/895)) and P2 ([#897](https://github.com/ebanx/woocommerce-gateway-ebanx/pull/897), [#898](https://github.com/ebanx/woocommerce-gateway-ebanx/pull/898), [#900](https://github.com/ebanx/woocommerce-gateway-ebanx/pull/900)). Rather than jumping straight into a single browser E2E tool, this document inventories the plugin's actual features and entrypoints and proposes a layered verification stack matched to each risk class.

---

## 1. Current State & Gaps

| Area | Current State in Repo | Gap |
|---|---|---|
| **CI workflows** | No `.github/workflows/` (only Wiz SAST/IaC/Vuln and Devin Review run on PRs). | No automated PHP syntax matrix, unit, integration, or UI checks on PRs. |
| **PHP unit tests** | `tests/unit/` has 2 legacy PHPUnit tests (`EbanxHelperTest.php`, `PaymentAdapterTest.php`) with `10up/wp_mock`. | Does not cover database allowlists, notice sanitization, Payment by Link auth, voucher auth, or PHP 8.2–8.5 compatibility. |
| **Live WP/WC integration** | Run ad hoc via disposable local scripts during P1/P2 (documented in `docs/verification/php-compatibility-and-payment-endpoints.md`). | Not committed, not repeatable in CI, and not guarding regressions on future PRs. |
| **Browser E2E** | `tests/woocommerce/` uses Cypress `3.4.1` (Node 10, 2019) with a broken `git://github.com/marak/Faker.js` dependency. | Unrunnable on modern Node/CI and predates `ebanx-js`, Castle tokenization, HPOS, and voucher CSP/headers. |

---

## 2. Plugin Feature & Entrypoint Inventory

### 2.1 Payment Gateways (28 gateways across 7 countries)
- **Cards (`BR`, `MX`, `CO`, `AR`):**
  - Credit Card (`WC_EBANX_Credit_Card_{BR,MX,CO,AR}_Gateway`) & Debit Card (`WC_EBANX_Debit_Card_Gateway` — MX).
  - Frontend tokenization via `https://ebanx-js.ebanx.com/latest/dist/ebanx.min.js` (`assets/js/credit-card.js`, `debit-card.js`, `card-helpers.js`, `checkout-fields.js`):
    - `castle_request_token` attached to `/ws/token` and checkout submission.
    - Payer-country-only documentary fields rendered (no extra LatAm fields leaked across countries).
    - Mastercard 2-series BIN support (`2221`–`2720`, including `223357`).
    - Instalments calculation & currency conversion (`templates/instalments.php`).
    - Saved cards in My Account (`WC_EBANX_My_Account`, `templates/my-account/ebanx-credit-cards.php`).
    - One-Click checkout (`WC_EBANX_One_Click`, `assets/js/one-click.js`, `templates/one-click/one-click.php`).
- **Cash / Vouchers (7 gateways):**
  - `banking-ticket` (BR), `oxxo` (MX), `spei` (MX), `baloto` (CO), `pagoefectivo` (PE), `pagosnet` (BO), `efectivo` (AR).
  - Thank You voucher rendering (`templates/{gateway}/payment-on-hold.php`, `assets/js/order-received.js`), iframe sizing, barcode/QR/PDF/print links, desktop & real mobile User-Agent flows.
- **Instant, Redirect & Bank Transfer:**
  - `pix` (BR), `tef` (BR), `bank-transfer` (BR), `eft` (CO), `safetypay` (PE/EC), `sencillito` (CL), `servipag` (CL), `flow-webpay` / `flow-multicaja` (CL).
- **Wallets (5 gateways):**
  - `machpay`, `mercadopago`, `nequi`, `paypal`, `picpay`.

### 2.2 HTTP & AJAX Entrypoints
- **`WC_EBANX_Api_Controller` (`?ebanx=...`):**
  - `order-received`: hex hash validation, order lookup (HPOS + legacy fallback), owner / `order_key` (`hash_equals`) / `manage_woocommerce` authorization, `Cache-Control: private, no-store`, `Referrer-Policy: no-referrer`, CSP, `wp_kses` allowing `data:` barcodes without `<meta http-equiv>`.
  - `capture-payment`: `manage_woocommerce` capability boundary, order/status validation (`CO`/`CA`/`capture_available=false`), zero outbound calls on denied paths.
  - `cancel-order`: authorization boundary, order lookup, safe local redirect (`WC_EBANX_Helper::safe_redirect()` including split-origin storefronts).
  - `retrieve-logs`: timing-safe `hash_equals()` key check (live vs sandbox isolation, invalid/empty/array keys return `[]` with zero deletions).
- **`WC_EBANX_Hooks`:**
  - Async payment status webhook notifications (`OP`/`CO`/`CA`/`PE`) and refund synchronization.
- **AJAX:**
  - `ebanx_update_converted_value` (`order_id` authorization, raw currency/instalments validation, null-safe output).

### 2.3 Order Storage, Admin & Database
- **HPOS & Classic CPT compatibility:**
  - `FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true )`.
  - Order CRUD reads/writes/lookups with HPOS **compatibility sync disabled** (`0` rows written to `wp_postmeta`), `meta_exists()` precedence (absent vs explicit `''` vs non-empty), legacy `postmeta` fallback restricted to `shop_order`/`shop_order_placehold` (no shadowing by unrelated newer posts).
  - Backward compatibility on Classic CPT WooCommerce (e.g., `5.7.1`).
- **Admin Payment by Link (`WC_EBANX_Payment_By_Link` + `woocommerce-gateway-ebanx.php`):**
  - Hooked only on `woocommerce_process_shop_order_meta` at priority `60` (generic `save_post` removed).
  - Nonce validation (`woocommerce_meta_nonce` / `_wpnonce`) + `can_edit_order()` (object-level `edit_shop_order`, WC `< 10.7` HPOS placeholder fallback, autosave/revision rejection) + in-request dedup.
- **Database (`WC_EBANX_Database`):**
  - `migrate()`, `insert()`, `select()`, `truncate()` with table/column allowlists and parameterized `$wpdb->prepare()` compatible with both WordPress `< 6.2` (no `%i`) and `>= 6.2`.
- **Admin Notices, Checker & Environment:**
  - `WC_EBANX_Notice` sanitization, `WC_EBANX_Checker`, `WC_EBANX_Environment` (CLI/cron with no `SERVER_NAME`, `WP_DEBUG` on and off).

---

## 3. Proposed 4-Layer Verification Stack

Each layer owns a distinct set of invariants so fast failures stay cheap and browser E2E stays focused and flake-free.

| Layer | Purpose & Invariants Verified | Runtime / Tooling | EBANX Dependency | Trigger & Target Budget |
|---|---|---|---|---|
| **L1 — Static & PHP Matrix** | Syntax (`php -l`) across supported PHP versions (`7.3`, `8.0`, `8.4`, `8.5`); static AST scan for undeclared dynamic properties; JS lint (`eslint`) on `assets/js/`. | GitHub Actions matrix (no DB/WP) | None | Every PR (~30s) |
| **L2 — Fast Unit (PHP + JS)** | Pure logic & security boundaries: `WC_EBANX_Helper` (safe redirect hosts, meta precedence), `WC_EBANX_Database` (allowlists, raw-SQL rejection), `WC_EBANX_Payment_Adapter`/`Validator`, `WC_EBANX_Notice`, `WC_EBANX_Environment` (CLI/no `SERVER_NAME`), and `assets/js/card-helpers.js` (Mastercard 2-series, masks, country fields). | PHPUnit (`composer test`) + `node --test` | None (pure unit) | Every PR (~15s) |
| **L3 — Live WP/WC Integration + HTTP Contract** | Real WordPress + WooCommerce + MySQL under `E_ALL` (`0` plugin warnings/deprecations, `0` `wpdb::prepare` `doing_it_wrong`):<br>• **Matrix:** WP `6.1.x` (`< 6.2`) + Classic WC, latest WP + Classic WC, latest WP + latest WC (**HPOS sync OFF**).<br>• All HTTP/AJAX entrypoints (`order-received` real headers/status, `capture-payment`, `cancel-order`, `retrieve-logs`, webhook/refund, `ebanx_update_converted_value`).<br>• Real `wp-admin` Payment by Link `POST` save (nonce, object-level auth, dedup, `0` `wp_postmeta` rows in HPOS).<br>• Split-origin (`home_url` ≠ `site_url` ≠ `admin_url`) redirect checks.<br>• Admin checker smoke with `WP_DEBUG` true/false and CLI without `SERVER_NAME`. | Versioned PHP/HTTP harness in `tests/integration/` + ephemeral MySQL/WP in GitHub Actions | Mocked HTTP (local stub / `pre_http_request` — zero real transactions) | Every PR (~2–3 min) |
| **L4 — Targeted Browser E2E** | Browser-only journeys that HTTP/PHP cannot verify:<br>• Card checkout tokenization (`ebanx-js`, `castle_request_token`, country-only documentary fields, Mastercard `223357`, double-submit guard).<br>• All 7 voucher Thank You flows (desktop + **real mobile User-Agent**, barcode/QR, PDF/print links, iframe sizing, CSP compliance).<br>• One-Click checkout modal & wp-admin Payment by Link UI. | Playwright against local WP/WC container (replaces obsolete Cypress `3.4.1`) | Mocked EBANX on PRs; optional **manual/nightly** Sandbox smoke with test keys | PRs touching `assets/js/`, `templates/`, `gateways/`, or `controllers/` (~3–5 min) + optional nightly Sandbox |

### Cross-Cutting Gates (Non-Negotiable)
1. **Zero real transactions in PR CI:** All PR checks use disposable local fixtures and mocked EBANX responses. Any EBANX Sandbox run is opt-in (manual workflow dispatch or scheduled nightly with isolated sandbox credentials).
2. **`E_ALL` zero-warning gate:** Every L2/L3 run fails on any PHP warning, notice, or deprecation originating in plugin files (excluding `vendor/`).
3. **Exact matrix transparency:** CI publishes exact WP, WooCommerce, PHP, and HPOS mode versions tested per job — never claiming compatibility for untested combinations.

---

## 4. Phased Rollout Plan

1. **PR 1 — L1 + L2 Foundation (`.github/workflows/ci.yml`, `tests/unit/`):**
   - Add PHP `7.3` / `8.0` / `8.4` / `8.5` lint + dynamic-property AST check + JS lint workflow.
   - Modernize PHPUnit unit suite and add `node --test` unit tests for `assets/js/card-helpers.js`.
2. **PR 2 — L3 Live WP/WC Integration + HTTP Harness (`tests/integration/`):**
   - Promote the P1/P2 verification suites into a clean, versioned harness running against ephemeral WP `6.1.7` (`< 6.2`), Classic WC, and latest WC with **HPOS sync OFF**, including real HTTP requests (`curl`/WP HTTP) and `WP_DEBUG` / CLI smoke checks.
3. **PR 3 — L4 Targeted Playwright E2E + Retire Legacy Cypress (`tests/e2e/`):**
   - Replace obsolete Cypress `3.4.1` (`tests/woocommerce/`) with Playwright covering card tokenization (`ebanx-js` + `castle_request_token` + `223357`), the 7 voucher Thank You flows (desktop + real mobile User-Agent), One-Click, and wp-admin Payment by Link.
   - Optionally add a `workflow_dispatch` Sandbox smoke job.

---

## 5. Open Questions for Review (`@tverderesi`)

1. **L3 WordPress/WooCommerce matrix:** Is `WP 6.1.x + Classic WC` + `Latest WP + Latest WC (HPOS sync OFF)` the right baseline for every PR, or should we also pin a WC `8.x–10.6` HPOS job (pre-`HposOrderCapabilityHelper`)?
2. **L4 Sandbox smoke:** Do we want a manual/nightly Sandbox Playwright job (using dedicated sandbox keys in GitHub Secrets), or keep CI 100% mocked EBANX and reserve Sandbox for release checklists?
3. **Legacy Cypress `3.4.1` (`tests/woocommerce/`):** OK to remove it in PR 3 once Playwright covers the core checkout/voucher/admin journeys?
