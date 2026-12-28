# Verification Gate: PHP 8+ Compatibility and Payment Endpoints

This guide defines the repeatable verification gate for PHP 8+ compatibility and security-sensitive payment endpoints in `woocommerce-gateway-ebanx`. Run it before bumping or releasing any version that modifies checkout validation, rate conversion, manual capture, order cancellation, or log retrieval.

## 1. Prerequisites

- **Disposable local instance only:** Use a local-only WordPress + WooCommerce instance bound to `127.0.0.1` / `localhost` with pinned versions (e.g., WordPress `7.2`, WooCommerce `10.x`, PHP `8.5.8`; also verify against PHP `8.0`/`8.4` and the plugin's declared PHP minimum when updating runtime support). Note: the legacy `docker-compose.yml` builds PHP 7.x and defaults to WooCommerce `5.7.1`, so PHP 8+ verification requires a PHP 8+ runtime container or local PHP 8+ server.
- **Seeded test fixtures:**
  - Two distinct non-admin customer accounts (`customer_a`, `customer_b`) and one `administrator` account.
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
- **`capture_payment` (admin list `?ebanx=capture-payment` and dropdown `woocommerce_order_action_ebanx_capture_order`):**
  - Missing/invalid `_wpnonce` on controller endpoint -> redirect, 0 EBANX calls.
  - Non-admin user (`customer_a` or anonymous) on both controller and dropdown paths -> redirect, 0 EBANX calls.
  - Admin attempting to capture invalid order ID, non-`on-hold` order, non-credit-card order, or order missing `_ebanx_payment_hash` -> redirect, 0 EBANX calls.

## 4. Authorized Paths, Parity, and HPOS Scope

- **Manual capture (authorized `administrator`):**
  - Exercise both the admin order list action (`WC_EBANX_Api_Controller::capture_payment`) and the order-actions dropdown (`WC_EBANX_Capture_Payment::capture_from_order_dropdown`) against mocked `paymentInfo()->findByHash` + `captureByHash` responses.
  - Verify `CO` (success) marks order paid (`payment_complete()`), adds the capture order note, and redirects to the order edit URL; verify `CA` (failed) transitions order to `failed` with note; verify `capture_available = false` aborts before `captureByHash`.
- **Order cancellation (authorized `customer_a`):**
  - With valid nonce on an eligible `on-hold` cash order with `_ebanx_payment_hash`, verify `cancelPayment()->request( $hash )` is called with the exact hash, `SUCCESS` sets status to `cancelled`, and redirects to `$order->get_view_order_url()`.
- **Log retrieval (`retrieve_logs`):**
  - Invalid/empty `integration_key` returns `[]` without leaking secrets or emitting PHP 8+ warnings when `live_private_key`/`sandbox_private_key` are unset.
- **HPOS Scope Note:**
  - The touched paths in `v2.1.1` (`WC_EBANX_Capture_Payment`, `WC_EBANX_Api_Controller::capture_payment`/`cancel_order`/`get_admin_order_url`, `WC_EBANX::ebanx_metabox_payment_link_save`) use WooCommerce order CRUD (`wc_get_order()`, `$order->get_meta()`, `$order->get_edit_order_url()`). Full plugin-wide HPOS compatibility (e.g., declaring `custom_order_tables` compatibility and migrating all remaining legacy `get_post_meta`/`update_post_meta` calls across other gateways) is **out of scope** for `v2.1.1`.

## 5. Evidence / Done Gate

Before merging and releasing, record on the PR:

1. Exact tested commit SHA and runtime/dependency versions (PHP, WordPress, WooCommerce, Node).
2. Named test cases covering Sections 2–4 with explicit `PASS`/`FAIL` counts and **zero** PHP warnings, deprecations, or fatals in logs.
3. Sanitized request/response fixtures (no live/sandbox keys, card numbers, or PII).
4. Automated test results (PHPUnit / integration / JS unit suites) and sandbox E2E evidence.
