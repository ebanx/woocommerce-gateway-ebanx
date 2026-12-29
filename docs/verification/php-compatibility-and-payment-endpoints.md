# Verification Gate: PHP 8+ Compatibility and Payment Endpoints

This guide defines the repeatable verification gate for PHP 8+ compatibility and security-sensitive payment endpoints in `woocommerce-gateway-ebanx`. Run it before bumping or releasing any version that modifies checkout validation, rate conversion, manual capture, order cancellation, or log retrieval.

## 1. Prerequisites

- **Disposable local instance only:** Use a local-only WordPress + WooCommerce instance bound to `127.0.0.1` / `localhost` with pinned versions (e.g., WordPress `7.2`, WooCommerce `10.x`, PHP `8.5.8`; also verify against PHP `8.0`/`8.4` and the plugin's declared PHP minimum when updating runtime support). Note: the legacy `docker-compose.yml` builds PHP 7.x and defaults to WooCommerce `5.7.1`, so PHP 8+ verification requires a PHP 8+ runtime container or local PHP 8+ server.
- **Seeded test fixtures:**
  - Two distinct customer accounts without `manage_woocommerce` (`customer_a`, `customer_b`), one `shop_manager` account (`manage_woocommerce` without `administrator` role), and one `administrator` account.
  - One guest order (`user_id = 0`) with a valid `order_key` (`wc_order_...`).
  - One `on-hold` EBANX credit-card order (`ebanx-credit-card-br`) owned by `customer_a` with `_ebanx_payment_hash` populated (and a second ineligible order without hash / in `processing` status).
  - One `on-hold` EBANX cash order (`ebanx-banking-ticket`) owned by `customer_a` with `_ebanx_payment_hash` populated (and a second ineligible `processing` / non-cash order).
- **Outbound EBANX calls:** Use stubbed/mocked HTTP responses (e.g., `pre_http_request` filter in WordPress) or explicitly approved sandbox responses. Never use production credentials or send real transactions.

## 2. PHP Compatibility (`E_ALL`, Zero Warnings/Deprecations/Fatals)

Run with `error_reporting(E_ALL)` and a strict error handler that fails on any `E_WARNING`, `E_NOTICE`, `E_DEPRECATED`, `E_USER_DEPRECATED`, or `Throwable`:

1. **Syntax & static checks:** `php -l` across all `.php` files and `node --check` across all `assets/js/*.js` files.
2. **Static hook callbacks:** Invoke `WC_EBANX_Checker::validate_document()` (valid/invalid AR DNI & CUIT and BR checkout), `WC_EBANX_Capture_Payment::add_auto_capture_dropdown( $actions, $order )` (valid `WC_Order`, `null` `$order` + `null` `$theorder`, and classic global `$theorder`), and `WC_EBANX_Capture_Payment::capture_from_order_dropdown( $order )`.
3. **Missing settings & empty gateway payloads:** Construct `WC_EBANX_Api` and `WC_EBANX_Credit_Card_Gateway` with empty/partial settings arrays; call `WC_EBANX_Payment_Adapter::get_brazilian_document()` with missing/non-array gateway payload; instantiate `WC_EBANX_Environment` with missing `SERVER_SOFTWARE`.
4. **Conversion `null` paths:** Exercise `ebanx_update_converted_value()` both when `show_local_amount = 'no'` (disabled) and when the exchange client throws an exception. Confirm empty HTTP `200` output and zero PHP 8.1+ KSES `preg_replace(null)` deprecations.
5. **Input validation matrix:** Test `ebanx_update_converted_value()` with supported and unsupported `country`, `currency`, and `instalments` (including `0`, negative, above country max, and unoffered terms for small cart totals).
6. **Non-order `save_post`:** Trigger `WC_EBANX::ebanx_metabox_payment_link_save( $post_id )` on a regular WordPress post/page ID (`wc_get_order()` returns `false`).
7. **Nullable exception constructor:** Instantiate `new WC_EBANX_Payment_Exception( 'msg', 'CODE' )` and `new WC_EBANX_Payment_Exception( 'msg', 'CODE', null )` under PHP 8.4/8.5 without implicit-nullable deprecations.
8. **Dynamic property deprecations (PHP 8.2–8.5):** Boot WordPress + WooCommerce with `E_ALL` and instantiate `WC_EBANX::get_instance()`, `WC_EBANX_Global_Gateway`, `WC_EBANX_Gateway`, all 24 country/payment gateways (`WC_EBANX_Credit_Card_{BR,MX,CO,AR}_Gateway`, `WC_EBANX_Multicaja_Gateway`, `WC_EBANX_Webpay_Gateway`, cash/wallet/transfer/Pix gateways), `WC_EBANX_Api_Controller`, `WC_EBANX_One_Click`, `WC_EBANX_Notice`, `WC_EBANX_Api`, `WC_EBANX_My_Account`, and `WC_EBANX_Environment`; assert **0** `E_DEPRECATED` (`Creation of dynamic property`) and **0** `E_WARNING` in plugin files (excluding third-party `vendor/ebanx/benjamin`).

## 3. Unauthorized Paths (Zero Outbound EBANX Calls)

Attach an outbound HTTP counter/guard (e.g., WordPress `pre_http_request` filter) and assert **0 outbound EBANX requests** and **no order status/meta mutations** for every rejected case:

- **`ebanx_update_converted_value` (`order_id` supplied):**
  - Invalid / non-existent `order_id` -> HTTP `403`.
  - Anonymous visitor (`user_id = 0`) requesting a customer order or guest order without `order_key` -> HTTP `403`.
  - `customer_b` requesting `customer_a`'s order -> HTTP `403`.
  - Wrong `order_key` -> HTTP `403`.
  - Valid `customer_a` (owner) OR guest with matching `order_key` -> HTTP `200` with converted HTML.
  - Ordinary cart conversion (no `order_id`) -> HTTP `200` with converted HTML.
- **`cancel_order` (`?ebanx=cancel-order`):**
  - Missing, invalid, or expired `_wpnonce` -> redirect to site URL, 0 EBANX calls, order unchanged.
  - Invalid / non-order `order_id` -> redirect, 0 EBANX calls.
  - Anonymous visitor (`user_id = 0`) attempting to cancel a guest order (`order->get_user_id() === 0`) -> redirect, 0 EBANX calls.
  - `customer_b` attempting to cancel `customer_a`'s order -> redirect, 0 EBANX calls.
  - `customer_a` attempting to cancel a non-`on-hold`, non-cash, or hashless order -> redirect, 0 EBANX calls.
- **`capture_payment` (order list `?ebanx=capture-payment` and dropdown `woocommerce_order_action_ebanx_capture_order`):**
  - Missing/invalid `_wpnonce` on controller endpoint -> redirect, 0 EBANX calls, no order mutations.
  - User without `manage_woocommerce` capability (`customer_a`, `subscriber`, or anonymous) on both UI entry points (`add_order_capture_button`, `add_auto_capture_dropdown`) and execution paths (controller + dropdown) -> UI hidden, execution redirects with 0 EBANX calls and no mutations.
  - Authorized `manage_woocommerce` user attempting to capture invalid order ID, non-`on-hold` order, non-credit-card order, or order missing `_ebanx_payment_hash` -> redirect, 0 EBANX calls, no mutations.

## 4. Authorized Paths, Parity, and HPOS Scope

- **Manual capture role matrix (`manage_woocommerce` capability):**
  - `administrator` (`manage_woocommerce = true`): sees list button and order-actions dropdown; executes capture.
  - `shop_manager` (`manage_woocommerce = true`, `administrator = false`): sees list button and order-actions dropdown; executes capture.
  - `customer` / anonymous / custom role without `manage_woocommerce`: UI hidden; controller and dropdown execution rejected with 0 EBANX calls and no mutations.
  - Exercise both the order list action (`WC_EBANX_Api_Controller::capture_payment`) and the order-actions dropdown (`WC_EBANX_Capture_Payment::capture_from_order_dropdown`) against mocked `paymentInfo()->findByHash` + `captureByHash` responses.
  - Verify `CO` (success) marks order paid (`payment_complete()`), adds the capture order note, and redirects to the order edit URL; verify `CA` (failed) transitions order to `failed` with note; verify `capture_available = false` aborts before `captureByHash`.
- **Order cancellation (authorized `customer_a`):**
  - With valid nonce on an eligible `on-hold` cash order with `_ebanx_payment_hash`, verify `cancelPayment()->request( $hash )` is called with the exact hash, `SUCCESS` sets status to `cancelled`, and redirects to `$order->get_view_order_url()`.
- **Log retrieval (`retrieve_logs`):**
  - Invalid/empty `integration_key` returns `[]` without leaking secrets or emitting PHP 8+ warnings when `live_private_key`/`sandbox_private_key` are unset.
- **HPOS Scope Note:**
  - The touched paths (`WC_EBANX_Capture_Payment`, `WC_EBANX_Api_Controller::capture_payment`/`cancel_order`/`order_received`/`get_admin_order_url`, `WC_EBANX::ebanx_metabox_payment_link_save`) use WooCommerce order CRUD (`wc_get_order()`, `$order->get_meta()`, `$order->get_edit_order_url()`), with legacy `get_post_meta()` fallback in `order_received` where `_ebanx_payment_hash` is still written to post meta. Full plugin-wide HPOS compatibility (e.g., declaring `custom_order_tables` compatibility and migrating all remaining legacy `get_post_meta`/`update_post_meta` calls across gateways) is **out of scope**.

## 5. Voucher Endpoint (`order_received`) and Notice Output (`WC_EBANX_Notice`)

- **Actual HTTP response headers (live WP/WooCommerce server, not mocks):**
  - Hit `/?ebanx=order-received&hash=<hash>&order_key=<key>` over HTTP against the local WordPress/WooCommerce server and inspect actual response headers:
    - `Cache-Control: private, no-store, no-cache, must-revalidate`
    - `Pragma: no-cache`
    - `Referrer-Policy: no-referrer`
    - `X-Content-Type-Options: nosniff`
    - `Content-Security-Policy` with `script-src 'none'; object-src 'none'; base-uri 'none'` and `frame-ancestors 'self'` (plus `home_url()` origin when split-origin).
- **Seven Thank You voucher flows (parity check):**
  - Seed disposable `on-hold` orders for all 7 cash gateways (`banking-ticket`, `oxxo`, `pagosnet`, `spei`, `pagoefectivo`, `baloto`, `efectivo`) with `_ebanx_payment_hash` and valid `order_key`.
  - Render each Thank You page and voucher iframe in real WordPress/WooCommerce with mocked EBANX ticket HTML (containing styles, tables, inline base64 `data:image/...` barcode/QR, SVG barcode, PDF/print links, and hostile `<script>`/`onerror=`/`<meta http-equiv="refresh">`).
  - Confirm voucher content, inline base64/SVG barcode/QR, PDF/print links, and iframe sizing render cleanly on desktop and mobile viewports (comparing before/after screenshots), while `<script>`, `onerror=`, and `http-equiv` are stripped.
- **Authorization & storage matrix (zero EBANX calls on rejections):**
  - Allowed (`200`): order owner, guest with matching `order_key`, and user with `manage_woocommerce`.
  - Rejected with **0 outbound EBANX calls** and **no mutations**: malformed hash (`400`), unknown hash (`404`), anonymous without key (`403`), wrong customer without key (`403`), wrong or array `order_key` (`403`).
  - Cover both same-origin (`site_url === home_url`) and split-origin (`site_url !== home_url`) storefronts, plus legacy `postmeta` storage (`_ebanx_payment_hash` stored only in postmeta).
- **`WC_EBANX_Notice` output:**
  - Confirm legitimate admin notices with links (`<a href="...">`) and existing view templates (`templates/views/html-notice-*.php`) render properly, while `<script>`/`onerror=` payloads are stripped, `../` view traversal is blocked, and `enqueue()` without a message throws `\Exception`.

## 6. WooCommerce HPOS (Custom Order Tables / Order CRUD)

Verify on a real WooCommerce store with **HPOS enabled** (`woocommerce_custom_orders_table_enabled = yes`) and **compatibility sync disabled** (`woocommerce_custom_orders_table_data_sync_enabled = no`), plus a classic CPT WooCommerce store for backward compatibility:

- **Compatibility declaration:** `FeaturesUtil::get_compatible_plugins_for_feature( 'custom_order_tables' )` lists `woocommerce-gateway-ebanx/woocommerce-gateway-ebanx.php` as compatible, and no fatal/warning occurs on older WooCommerce versions without `FeaturesUtil`.
- **Order CRUD writes with 0 `wp_postmeta` writes:** Creating orders and running gateway `save_order_meta_fields()` persists `_ebanx_payment_hash` and method-specific metadata (`_boleto_url`, `_qr_code_value`, `_ebanx_payment_refunds`, etc.) in `wp_wc_orders_meta` with **0 rows written to `wp_postmeta`** when sync is disabled.
- **Order CRUD reads & lookups:** `thankyou_page()`, `WC_EBANX_Helper::get_order_id_by_meta_key_and_value()`, `WC_EBANX_Api_Controller::find_order_by_payment_hash()`, `WC_EBANX_Payment_Adapter`, `WC_EBANX_Payment_Validator`, `WC_EBANX_My_Account::order_details()`, `WC_EBANX::ebanx_admin_order_details()`, and `WC_EBANX_Payment_By_Link::can_create_payment()` all operate cleanly on HPOS orders under `E_ALL` with zero plugin warnings/deprecations.
- **Legacy `postmeta` fallback & isolation:** Pre-migration orders with metadata stored only in `wp_postmeta` remain readable via `WC_EBANX_Helper::get_order_meta()` and resolvable via `get_order_id_by_meta_key_and_value()`, while unrelated `wp_posts` rows (e.g., `post_type = 'post'`) never leak metadata or resolve as orders.

## 7. Parameterized SQL Queries (`WC_EBANX_Database` & `WC_EBANX_Helper`)

- **`WC_EBANX_Database::select()` & `truncate()`:**
  - Confirm structured `array( 'integration_key' => $key )` selects and deletes only matching rows via `$wpdb->prepare()` / `$wpdb->delete()`, with **zero** `$wpdb->prepare()` `doing_it_wrong` notices.
  - Confirm raw SQL strings, unknown table aliases, and disallowed column names are rejected without executing SQL.
  - Confirm SQL-injection-like `integration_key` values (e.g. `' OR '1'='1`) are safely bound as literals and cannot read or delete other rows.
- **`WC_EBANX_Helper::get_post_id_by_meta_key_and_value()`:**
  - Confirm native WordPress `get_posts()` `meta_query` lookup returns the exact matching `post_id` (including trashed orders), restricts order-specific fallback in `get_order_id_by_meta_key_and_value()` to `shop_order`/`shop_order_placehold` so newer unrelated posts cannot shadow orders, and safely treats SQL metacharacters as literals.

## 8. Evidence / Done Gate

Before merging and releasing, record on the PR:

1. Exact tested commit SHA and runtime/dependency versions (PHP, WordPress, WooCommerce, Node).
2. Named test cases covering Sections 2–7 with explicit `PASS`/`FAIL` counts and **zero** PHP warnings, deprecations, or fatals in logs.
3. Sanitized request/response fixtures (no live/sandbox keys, card numbers, or PII).
4. Automated test results (PHPUnit / integration / JS unit suites) and live local WP/WooCommerce verification evidence.
