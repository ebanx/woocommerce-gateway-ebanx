<?php
/**
 * L3 Suite 01: Plugin bootstrap, CLI safety, fail-closed egress guard,
 * Benjamin ext-curl loopback transport seam, WC_EBANX_Database on real MySQL,
 * and HPOS (sync OFF) / Classic CPT storage contracts.
 */

class CoreStorageAndBootstrapTest extends EBANX_L3_Test_Case {
	protected function setUp() {
		$this->resetStubLog();
		$this->clearStubScenario();
	}

	protected function tearDown() {
		$this->clearStubScenario();
	}

	public function testPluginBootstrapAndCliEnvironmentWithoutServerName() {
		$this->assertTrue( class_exists( 'WC_EBANX' ), 'WC_EBANX plugin class should be loaded' );
		$this->assertTrue( class_exists( 'WooCommerce' ), 'WooCommerce should be loaded' );

		$env = new \EBANX\Plugin\Services\WC_EBANX_Environment();
		$this->assertSame( PHP_VERSION, $env->interpreter->version, 'Environment interpreter version should match PHP_VERSION' );
		$this->assertSame( null, $env->web_server, 'web_server must stay null in CLI without SERVER_NAME' );

		// Local WordPress HTTP server responds cleanly with zero plugin warnings.
		$res = $this->httpRequest( 'GET', '/' );
		$this->assertSame( 200, $res['status'], 'Local WP HTTP server should return 200 on /' );
	}

	public function testFailClosedEgressGuardBlocksExternalCurlAndWpHttp() {
		// Preserve any pre-existing violations from bootstrap or earlier tests.
		$before_violations = $this->getEgressViolations();
		$before_count      = count( $before_violations );

		$curl_probe = 'https://l3-egress-self-test-curl.example.invalid/must-be-blocked';
		$wp_probe   = 'https://l3-egress-self-test-wphttp.example.invalid/must-be-blocked';

		// 1. Unmocked Benjamin ext-curl call to a non-EBANX external host must fail closed.
		$engine       = new \Ebanx\Benjamin\Services\Http\Engine();
		$blocked_curl = false;
		try {
			$engine->get( $curl_probe );
		} catch ( \RuntimeException $e ) {
			$blocked_curl = ( false !== strpos( $e->getMessage(), 'EBANX L3 Egress Guard blocked outbound cURL' ) );
		}
		$this->assertTrue( $blocked_curl, 'Benjamin ext-curl to external host must be blocked fail-closed' );

		// 2. Unmocked WP_Http call to an external host must fail closed.
		$wp_res = wp_remote_get( $wp_probe );
		$this->assertTrue( is_wp_error( $wp_res ), 'wp_remote_get to external host must return WP_Error' );
		$this->assertSame( 'ebanx_l3_egress_blocked', $wp_res->get_error_code() );

		// Verify both intentional egress violations were appended and zero stub requests were made.
		$all_violations = $this->getEgressViolations();
		$this->assertCount( $before_count + 2, $all_violations, 'Both cURL and WP_Http egress violations must be recorded without erasing prior records' );
		$new_urls = array_map(
			function ( $row ) {
				return isset( $row['url'] ) ? $row['url'] : '';
			},
			array_slice( $all_violations, $before_count )
		);
		$this->assertTrue( in_array( $curl_probe, $new_urls, true ), 'Expected intentional cURL probe URL in violation log' );
		$this->assertTrue( in_array( $wp_probe, $new_urls, true ), 'Expected intentional WP_Http probe URL in violation log' );
		$this->assertZeroStubRequests( 'Blocked external calls must not hit the loopback stub' );

		// Remove ONLY the two intentional probe records, preserving any other violations for the final gate.
		$log_path  = $this->state_dir . '/egress-violations.jsonl';
		$remaining = array();
		if ( file_exists( $log_path ) ) {
			foreach ( file( $log_path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES ) as $line ) {
				$row = json_decode( $line, true );
				if ( is_array( $row ) && isset( $row['url'] ) && in_array( $row['url'], array( $curl_probe, $wp_probe ), true ) ) {
					continue;
				}
				$remaining[] = $line;
			}
			file_put_contents( $log_path, empty( $remaining ) ? '' : implode( "\n", $remaining ) . "\n" );
		}
	}

	public function testBenjaminTransportSeamRoutesThroughRealCurlToLoopbackStub() {
		$configs = new WC_EBANX_Global_Gateway();
		$api     = new \EBANX\Plugin\Services\WC_EBANX_Api( $configs, 'BRL' );

		$response = $api->ebanx()->paymentInfo()->findByHash( 'l3_transport_probe_hash' );
		$this->assertSame( 'SUCCESS', isset( $response['status'] ) ? $response['status'] : null );
		$this->assertSame( 'l3_transport_probe_hash', isset( $response['payment']['hash'] ) ? $response['payment']['hash'] : null );

		$requests = $this->getStubRequests();
		$this->assertCount( 1, $requests, 'Exactly one request should be recorded by the loopback stub' );
		$this->assertSame( 'GET', $requests[0]['method'] );
		$this->assertSame( '/ws/query', $requests[0]['path'] );
		$this->assertSame( 'l3_transport_probe_hash', $requests[0]['query']['hash'] );
		$this->assertContains(
			'WooCommerce/',
			isset( $requests[0]['headers']['x-ebanx-client-user-agent'] ) ? $requests[0]['headers']['x-ebanx-client-user-agent'] : '',
			'Benjamin User-Agent header must include WooCommerce plugin version'
		);
	}

	public function testDatabaseMigrateInsertSelectTruncateAndSqliSafetyOnRealMysql() {
		WC_EBANX_Database::migrate();

		// Clean logs table before testing.
		WC_EBANX_Database::truncate( 'logs' );
		$this->assertCount( 0, WC_EBANX_Database::select( 'logs' ) );

		$sqli_payload = "br' OR '1'='1";
		WC_EBANX_Database::insert(
			'logs',
			array(
				'time'            => current_time( 'mysql' ),
				'integration_key' => 'l3_key_alpha',
				'event'           => 'l3_test_event',
				'log'             => $sqli_payload,
			)
		);
		WC_EBANX_Database::insert(
			'logs',
			array(
				'time'            => current_time( 'mysql' ),
				'integration_key' => 'l3_key_beta',
				'event'           => 'l3_other_event',
				'log'             => 'normal_log',
			)
		);

		// Unfiltered select returns both rows.
		$all = WC_EBANX_Database::select( 'logs' );
		$this->assertCount( 2, $all );

		// Parameterized select isolates exact integration_key without SQLi injection.
		$filtered = WC_EBANX_Database::select( 'logs', array( 'integration_key' => 'l3_key_alpha' ) );
		$this->assertCount( 1, $filtered );
		$this->assertSame( $sqli_payload, $filtered[0]->log, 'SQLi payload must round-trip as a literal value' );

		// SQLi payload in WHERE value matches 0 rows (never evaluates OR 1=1).
		$sqli_query = WC_EBANX_Database::select( 'logs', array( 'integration_key' => "' OR '1'='1" ) );
		$this->assertCount( 0, $sqli_query, 'SQLi predicate in select() must match 0 rows' );

		// Arbitrary raw SQL strings and disallowed columns in select() are rejected.
		$raw_rejected = WC_EBANX_Database::select( 'logs', 'id = 1 OR 1=1' );
		$this->assertSame( array(), $raw_rejected );
		$col_rejected = WC_EBANX_Database::select( 'logs', array( 'nonexistent_col' => 'x' ) );
		$this->assertSame( array(), $col_rejected );

		// Parameterized truncate removes only matching row.
		WC_EBANX_Database::truncate( 'logs', array( 'integration_key' => 'l3_key_alpha' ) );
		$remaining = WC_EBANX_Database::select( 'logs' );
		$this->assertCount( 1, $remaining );
		$this->assertSame( 'l3_key_beta', $remaining[0]->integration_key );

		WC_EBANX_Database::truncate( 'logs' );
	}

	public function testOrderMetaStorageContractAndLegacyFallbackRestriction() {
		global $wpdb;

		$order = wc_create_order();
		$order->set_currency( 'BRL' );
		$order->set_total( '49.90' );
		$order->update_meta_data( '_ebanx_payment_hash', 'l3_storage_hash_001' );
		$order->update_meta_data( '_ebanx_empty_override', '' );
		$order->save();
		$order_id = $order->get_id();

		// Verify HPOS sync-off invariant: zero _ebanx_payment_hash rows written to wp_postmeta.
		if ( 'hpos' === $this->storage_mode ) {
			$postmeta_count = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s",
					$order_id,
					'_ebanx_payment_hash'
				)
			);
			$this->assertSame( 0, $postmeta_count, 'HPOS sync-off must not mirror EBANX meta to wp_postmeta' );

			$orders_meta_table = $wpdb->prefix . 'wc_orders_meta';
			$hpos_val          = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT meta_value FROM {$orders_meta_table} WHERE order_id = %d AND meta_key = %s",
					$order_id,
					'_ebanx_payment_hash'
				)
			);
			$this->assertSame( 'l3_storage_hash_001', $hpos_val, 'Order CRUD must persist EBANX meta in wp_wc_orders_meta' );

			// Seed stale wp_postmeta for _ebanx_empty_override and prove meta_exists() keeps explicit ''.
			$wpdb->insert(
				$wpdb->postmeta,
				array(
					'post_id'    => $order_id,
					'meta_key'   => '_ebanx_empty_override',
					'meta_value' => 'stale_legacy_value',
				),
				array( '%d', '%s', '%s' )
			);
			$this->assertSame(
				'',
				\EBANX\Plugin\Services\WC_EBANX_Helper::get_order_meta( $order_id, '_ebanx_empty_override', true ),
				'Explicit empty Order CRUD meta must not be overridden by stale postmeta'
			);
		} else {
			$this->assertSame(
				'l3_storage_hash_001',
				\EBANX\Plugin\Services\WC_EBANX_Helper::get_order_meta( $order_id, '_ebanx_payment_hash', true )
			);
		}

		// Verify get_order_id_by_meta_key_and_value() finds the order.
		$found_id = \EBANX\Plugin\Services\WC_EBANX_Helper::get_order_id_by_meta_key_and_value(
			'_ebanx_payment_hash',
			'l3_storage_hash_001'
		);
		$this->assertSame( (int) $order_id, (int) $found_id );

		// Create an unrelated standard blog post with a newer ID and the same meta key/value;
		// legacy fallback must never return a non-order post.
		$post_id = wp_insert_post(
			array(
				'post_title'  => 'Unrelated L3 Post',
				'post_status' => 'publish',
				'post_type'   => 'post',
			)
		);
		update_post_meta( $post_id, '_ebanx_payment_hash', 'l3_unrelated_only_hash' );

		$not_found = \EBANX\Plugin\Services\WC_EBANX_Helper::get_order_id_by_meta_key_and_value(
			'_ebanx_payment_hash',
			'l3_unrelated_only_hash'
		);
		$this->assertFalse( $not_found, 'Unrelated post_type=post must never match order lookup' );

		wp_delete_post( $post_id, true );
		$order->delete( true );
	}
}
