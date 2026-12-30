<?php
/**
 * L3 Suite 02: Real HTTP & AJAX endpoint verification against the local WP HTTP server.
 *
 * Covers:
 * - ?ebanx=order-received (400/403/404/200, auth boundaries, Cache-Control,
 *   Referrer-Policy, X-Content-Type-Options, CSP, data: barcode preservation)
 * - ?ebanx=retrieve-logs (hash_equals key auth, zero DB mutation on invalid key)
 * - ?ebanx=capture-payment (manage_woocommerce + nonce, zero egress on rejection)
 * - ?ebanx=cancel-order (owner + nonce + cash gateway, zero egress on rejection)
 * - wp-admin/admin-ajax.php?action=ebanx_update_converted_value (validation & null safety)
 */

class HttpEndpointsAndAuthTest extends EBANX_L3_Test_Case {
	private $cookie_jars = array();

	protected function setUp() {
		$this->resetStubLog();
		$this->clearStubScenario();
	}

	protected function tearDown() {
		$this->clearStubScenario();
		foreach ( $this->cookie_jars as $jar ) {
			if ( file_exists( $jar ) ) {
				@unlink( $jar );
			}
		}
		$this->cookie_jars = array();
		wp_set_current_user( 0 );
	}

	private function loginAs( $username, $password ) {
		$jar                 = tempnam( sys_get_temp_dir(), 'ebanx_l3_cookie_' );
		$this->cookie_jars[] = $jar;

		// Prime test cookie on wp-login.php.
		$this->httpRequest( 'GET', '/wp-login.php', array( 'cookie_jar' => $jar ) );

		$res = $this->httpRequest(
			'POST',
			'/wp-login.php',
			array(
				'cookie_jar'       => $jar,
				'follow_redirects' => false,
				'body'             => array(
					'log'        => $username,
					'pwd'        => $password,
					'wp-submit'  => 'Log In',
					'testcookie' => '1',
				),
			)
		);

		$this->assertSame( 302, $res['status'], "Login as {$username} should redirect with 302" );
		return $jar;
	}

	private function createNonceForUser( $login, $action ) {
		$user = get_user_by( 'login', $login );
		$this->assertTrue( $user instanceof WP_User, "User {$login} must exist" );

		// Match the exact session token used by WP for cookie-authenticated requests?
		// WP's wp_verify_nonce() ties nonces to the user's session token, so we fetch
		// a nonce inside a real HTTP request? Wait: WP_User with no cookie token differs
		// from cookie session token! Read the real session token from the cookie jar.
		return $user;
	}

	private function extractSessionTokenFromJar( $cookie_jar ) {
		if ( ! file_exists( $cookie_jar ) ) {
			return '';
		}
		$contents = file_get_contents( $cookie_jar );
		if ( preg_match( '/wordpress_logged_in_[^\t]+\t([^\r\n]+)/', $contents, $m ) ) {
			$cookie_val = urldecode( trim( $m[1] ) );
			$parts      = explode( '|', $cookie_val );
			if ( isset( $parts[2] ) ) {
				return $parts[2];
			}
		}
		return '';
	}

	private function createHttpNonce( $user_id, $cookie_jar, $action ) {
		$token = $this->extractSessionTokenFromJar( $cookie_jar );
		$i     = wp_nonce_tick();
		return substr( wp_hash( $i . '|' . $action . '|' . (int) $user_id . '|' . $token, 'nonce' ), -12, 10 );
	}

	public function testOrderReceivedAuthHeadersCspAndSanitization() {
		$customer = get_user_by( 'login', 'customer' );
		$hash     = 'abcdef0123456789abcdef0123456789';

		$order = wc_create_order();
		$order->set_customer_id( $customer->ID );
		$order->set_payment_method( 'ebanx-banking-ticket' );
		$order->set_status( 'on-hold' );
		$order->update_meta_data( '_ebanx_payment_hash', $hash );
		$order->save();
		$order_key = $order->get_order_key();

		// 1. Invalid hash format -> 400 + zero stub calls.
		$bad_hash = $this->httpRequest( 'GET', '/?ebanx=order-received&hash=not-valid-hex!' );
		$this->assertSame( 400, $bad_hash['status'], 'Malformed hash must return HTTP 400' );
		$this->assertZeroStubRequests( 'Malformed hash must make zero outbound stub requests' );

		// 2. Valid hex hash with no matching order -> 404 + zero stub calls.
		$missing = $this->httpRequest( 'GET', '/?ebanx=order-received&hash=11111111111111111111111111111111' );
		$this->assertSame( 404, $missing['status'], 'Unknown order hash must return HTTP 404' );
		$this->assertZeroStubRequests( 'Unknown order hash must make zero outbound stub requests' );

		// 3. Guest without order_key -> 403 + zero stub calls.
		$guest = $this->httpRequest( 'GET', '/?ebanx=order-received&hash=' . $hash );
		$this->assertSame( 403, $guest['status'], 'Unauthenticated request without order_key must return HTTP 403' );
		$this->assertZeroStubRequests( 'Unauthenticated 403 must make zero outbound stub requests' );

		// 4. Guest with wrong order_key -> 403 + zero stub calls.
		$wrong_key = $this->httpRequest( 'GET', '/?ebanx=order-received&hash=' . $hash . '&order_key=wc_order_wrong' );
		$this->assertSame( 403, $wrong_key['status'], 'Wrong order_key must return HTTP 403' );
		$this->assertZeroStubRequests( 'Wrong order_key 403 must make zero outbound stub requests' );

		// 5. Logged-in non-owner subscriber -> 403 + zero stub calls.
		$sub_jar = $this->loginAs( 'subscriber', 'ebanx-l3-sub-pass' );
		$sub_res = $this->httpRequest( 'GET', '/?ebanx=order-received&hash=' . $hash, array( 'cookie_jar' => $sub_jar ) );
		$this->assertSame( 403, $sub_res['status'], 'Non-owner subscriber must receive HTTP 403' );
		$this->assertZeroStubRequests( 'Non-owner subscriber 403 must make zero outbound stub requests' );

		// 6. Valid order_key -> 200 with strict security headers, CSP, and data: barcode preserved.
		$ok_key = $this->httpRequest( 'GET', '/?ebanx=order-received&hash=' . $hash . '&order_key=' . rawurlencode( $order_key ) );
		$this->assertSame( 200, $ok_key['status'], 'Valid order_key must return HTTP 200' );
		$this->assertContains( 'no-store', isset( $ok_key['headers']['cache-control'] ) ? $ok_key['headers']['cache-control'] : '' );
		$this->assertSame( 'no-referrer', isset( $ok_key['headers']['referrer-policy'] ) ? $ok_key['headers']['referrer-policy'] : '' );
		$this->assertSame( 'nosniff', isset( $ok_key['headers']['x-content-type-options'] ) ? $ok_key['headers']['x-content-type-options'] : '' );
		$csp = isset( $ok_key['headers']['content-security-policy'] ) ? $ok_key['headers']['content-security-policy'] : '';
		$this->assertContains( "script-src 'none'", $csp );
		$this->assertContains( "frame-ancestors 'self'", $csp );
		$this->assertContains( 'data:image/png;base64,', $ok_key['body'], 'Barcode data URI must survive wp_kses sanitization' );
		$ok_paths = array_map(
			function ( $r ) {
				return $r['path'];
			},
			$this->getStubRequests()
		);
		$this->assertSame( array( '/ws/query', '/print/' ), $ok_paths, 'Authorized voucher render should query payment and fetch print HTML' );

		// 7. Logged-in order owner -> 200.
		$cust_jar = $this->loginAs( 'customer', 'ebanx-l3-customer-pass' );
		$cust_res = $this->httpRequest( 'GET', '/?ebanx=order-received&hash=' . $hash, array( 'cookie_jar' => $cust_jar ) );
		$this->assertSame( 200, $cust_res['status'], 'Order owner must receive HTTP 200' );

		// 8. Logged-in shop_manager (manage_woocommerce) -> 200.
		$mgr_jar = $this->loginAs( 'manager', 'ebanx-l3-manager-pass' );
		$mgr_res = $this->httpRequest( 'GET', '/?ebanx=order-received&hash=' . $hash, array( 'cookie_jar' => $mgr_jar ) );
		$this->assertSame( 200, $mgr_res['status'], 'shop_manager must receive HTTP 200' );

		$order->delete( true );
	}

	public function testRetrieveLogsAuthAndZeroMutationOnInvalidKey() {
		WC_EBANX_Database::migrate();
		WC_EBANX_Database::truncate( 'logs' );
		WC_EBANX_Database::insert(
			'logs',
			array(
				'time'            => current_time( 'mysql' ),
				'integration_key' => 'l3_stub_sandbox_private_key',
				'event'           => 'l3_http_log_test',
				'log'             => 'payload_ok',
			)
		);

		// Invalid integration_key returns [] and leaves DB untouched.
		$bad = $this->httpRequest( 'GET', '/?ebanx=retrieve-logs&integration_key=wrong_key' );
		$this->assertSame( 200, $bad['status'] );
		$this->assertSame( '[]', trim( $bad['body'] ) );
		$this->assertCount( 1, WC_EBANX_Database::select( 'logs' ), 'Invalid key must not truncate logs' );
		$this->assertZeroStubRequests();

		// Valid sandbox_private_key returns the log row and truncates it.
		$good = $this->httpRequest( 'GET', '/?ebanx=retrieve-logs&integration_key=l3_stub_sandbox_private_key' );
		$this->assertSame( 200, $good['status'] );
		$rows = json_decode( $good['body'], true );
		$this->assertTrue( is_array( $rows ) && 1 === count( $rows ), 'Valid key should return 1 log row' );
		$this->assertSame( 'l3_http_log_test', $rows[0]['event'] );
		$this->assertCount( 0, WC_EBANX_Database::select( 'logs' ), 'Valid retrieve-logs should truncate returned rows' );
	}

	public function testCapturePaymentCapabilityNonceAndSuccessPath() {
		$order = wc_create_order();
		$order->set_payment_method( 'ebanx-credit-card-br' );
		$order->set_status( 'on-hold' );
		$order->update_meta_data( '_ebanx_payment_hash', 'aaaa1111bbbb2222cccc3333dddd4444' );
		$order->save();
		$order_id = $order->get_id();

		// 1. Unauthenticated guest -> redirected, 0 stub calls, status unchanged.
		$guest = $this->httpRequest( 'GET', '/?ebanx=capture-payment&order_id=' . $order_id );
		$this->assertSame( 302, $guest['status'] );
		$this->assertZeroStubRequests( 'Guest capture-payment must make zero outbound calls' );
		wp_cache_flush();
		$this->assertSame( 'on-hold', wc_get_order( $order_id )->get_status(), 'Guest capture-payment must leave order on-hold' );

		// 2. Subscriber with forged nonce -> redirected, 0 stub calls, status unchanged.
		$sub_jar   = $this->loginAs( 'subscriber', 'ebanx-l3-sub-pass' );
		$sub_user  = get_user_by( 'login', 'subscriber' );
		$sub_nonce = $this->createHttpNonce( $sub_user->ID, $sub_jar, 'ebanx_capture_payment_' . $order_id );
		$sub_res   = $this->httpRequest(
			'GET',
			'/?ebanx=capture-payment&order_id=' . $order_id . '&_wpnonce=' . $sub_nonce,
			array( 'cookie_jar' => $sub_jar )
		);
		$this->assertSame( 302, $sub_res['status'] );
		$this->assertZeroStubRequests( 'Subscriber without manage_woocommerce must make zero outbound calls' );
		wp_cache_flush();
		$this->assertSame( 'on-hold', wc_get_order( $order_id )->get_status(), 'Subscriber capture-payment must leave order on-hold' );

		// 3. shop_manager with bad nonce -> redirected, 0 stub calls, status unchanged.
		$mgr_jar = $this->loginAs( 'manager', 'ebanx-l3-manager-pass' );
		$bad_res = $this->httpRequest(
			'GET',
			'/?ebanx=capture-payment&order_id=' . $order_id . '&_wpnonce=badnonce',
			array( 'cookie_jar' => $mgr_jar )
		);
		$this->assertSame( 302, $bad_res['status'] );
		$this->assertZeroStubRequests( 'Bad nonce capture-payment must make zero outbound calls' );
		wp_cache_flush();
		$this->assertSame( 'on-hold', wc_get_order( $order_id )->get_status(), 'Bad nonce capture-payment must leave order on-hold' );

		// 4. shop_manager with valid nonce -> hits /ws/capture via loopback stub and updates order.
		$mgr_user  = get_user_by( 'login', 'manager' );
		$mgr_nonce = $this->createHttpNonce( $mgr_user->ID, $mgr_jar, 'ebanx_capture_payment_' . $order_id );
		$this->setStubScenario(
			array(
				'/ws/query' => array(
					'status'  => 'SUCCESS',
					'payment' => array(
						'hash'              => 'aaaa1111bbbb2222cccc3333dddd4444',
						'status'            => 'PE',
						'capture_available' => true,
					),
				),
			)
		);
		$ok_res = $this->httpRequest(
			'GET',
			'/?ebanx=capture-payment&order_id=' . $order_id . '&_wpnonce=' . $mgr_nonce,
			array( 'cookie_jar' => $mgr_jar )
		);
		$this->assertSame( 302, $ok_res['status'] );
		$requests = $this->getStubRequests();
		$paths    = array_map(
			function ( $r ) {
				return $r['path'];
			},
			$requests
		);
		$this->assertContains( '/ws/capture', $paths, 'Authorized capture must call /ws/capture through Benjamin stub' );

		wp_cache_flush();
		$reloaded = wc_get_order( $order_id );
		$this->assertTrue(
			in_array( $reloaded->get_status(), array( 'processing', 'completed' ), true ),
			'Captured order should transition via payment_complete() to processing or completed, got: ' . $reloaded->get_status()
		);

		$order->delete( true );
	}

	public function testCancelOrderOwnershipNonceAndSuccessPath() {
		$customer = get_user_by( 'login', 'customer' );
		$order    = wc_create_order();
		$order->set_customer_id( $customer->ID );
		$order->set_payment_method( 'ebanx-banking-ticket' );
		$order->set_status( 'on-hold' );
		$order->update_meta_data( '_ebanx_payment_hash', 'ffff1111eeee2222dddd3333cccc4444' );
		$order->save();
		$order_id = $order->get_id();

		// 1. Guest -> 302, 0 stub calls, status still on-hold.
		$guest = $this->httpRequest( 'GET', '/?ebanx=cancel-order&order_id=' . $order_id . '&user_id=' . $customer->ID );
		$this->assertSame( 302, $guest['status'] );
		$this->assertZeroStubRequests( 'Guest cancel-order must make zero outbound calls' );
		wp_cache_flush();
		$this->assertSame( 'on-hold', wc_get_order( $order_id )->get_status(), 'Guest cancel-order must leave order on-hold' );

		// 2. Different logged-in user -> 302, 0 stub calls, status still on-hold.
		$sub_jar   = $this->loginAs( 'subscriber', 'ebanx-l3-sub-pass' );
		$sub_user  = get_user_by( 'login', 'subscriber' );
		$sub_nonce = $this->createHttpNonce( $sub_user->ID, $sub_jar, 'ebanx_cancel_order_' . $order_id );
		$other     = $this->httpRequest(
			'GET',
			'/?ebanx=cancel-order&order_id=' . $order_id . '&user_id=' . $sub_user->ID . '&_wpnonce=' . $sub_nonce,
			array( 'cookie_jar' => $sub_jar )
		);
		$this->assertSame( 302, $other['status'] );
		$this->assertZeroStubRequests( 'Non-owner cancel-order must make zero outbound calls' );
		wp_cache_flush();
		$this->assertSame( 'on-hold', wc_get_order( $order_id )->get_status(), 'Non-owner cancel-order must leave order on-hold' );

		// 3. Order owner with valid nonce -> calls /ws/cancel and marks order cancelled.
		$cust_jar   = $this->loginAs( 'customer', 'ebanx-l3-customer-pass' );
		$cust_nonce = $this->createHttpNonce( $customer->ID, $cust_jar, 'ebanx_cancel_order_' . $order_id );
		$ok         = $this->httpRequest(
			'GET',
			'/?ebanx=cancel-order&order_id=' . $order_id . '&user_id=' . $customer->ID . '&_wpnonce=' . $cust_nonce,
			array( 'cookie_jar' => $cust_jar )
		);
		$this->assertSame( 302, $ok['status'] );
		$requests = $this->getStubRequests();
		$this->assertCount( 1, $requests );
		$this->assertSame( '/ws/cancel', $requests[0]['path'] );

		wp_cache_flush();
		$reloaded = wc_get_order( $order_id );
		$this->assertSame( 'cancelled', $reloaded->get_status(), 'Cancelled order must transition to cancelled' );

		$order->delete( true );
	}

	public function testAjaxUpdateConvertedValueValidationAndNullSafety() {
		$cases = array(
			array( 'country' => 'br', 'currency' => 'BRL', 'instalments' => '1', 'expected' => 200 ),
			array( 'country' => 'br', 'currency' => 'BRL', 'instalments' => '0', 'expected' => 400 ),
			array( 'country' => 'xx', 'currency' => 'ZZZ', 'instalments' => '-5', 'expected' => 400 ),
			array( 'country' => 'mx', 'currency' => 'MXN', 'instalments' => '99', 'expected' => 400 ),
		);

		foreach ( $cases as $case ) {
			$expected = $case['expected'];
			unset( $case['expected'] );
			$res = $this->httpRequest(
				'POST',
				'/wp-admin/admin-ajax.php',
				array(
					'body' => array_merge(
						array( 'action' => 'ebanx_update_converted_value' ),
						$case
					),
				)
			);
			$this->assertSame(
				$expected,
				$res['status'],
				'AJAX ebanx_update_converted_value must return expected HTTP status for ' . json_encode( $case )
			);
		}
	}
}
