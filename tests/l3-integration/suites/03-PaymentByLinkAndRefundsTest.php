<?php
/**
 * L3 Suite 03: Admin Payment by Link (object-level auth, pre-10.7 HPOS fallback,
 * nonce, dedup, zero postmeta writes when sync=no) and Gateway Refunds
 * (full/partial success, provider error, unknown hash with zero egress/mutation).
 */

class PaymentByLinkAndRefundsTest extends EBANX_L3_Test_Case {
	protected function setUp() {
		$this->resetStubLog();
		$this->clearStubScenario();
		$_POST    = array();
		$_REQUEST = array();
	}

	protected function tearDown() {
		$this->clearStubScenario();
		$_POST    = array();
		$_REQUEST = array();
		wp_set_current_user( 0 );
	}

	private function createBillableOrder() {
		$order = wc_create_order();
		$order->set_currency( 'BRL' );
		$order->set_total( '150.00' );
		$order->set_billing_first_name( 'Maria' );
		$order->set_billing_last_name( 'Silva' );
		$order->set_billing_email( 'maria.l3@ebanx-test.local' );
		$order->set_billing_country( 'BR' );
		$order->set_billing_address_1( 'Rua Marechal Deodoro, 630' );
		$order->set_billing_city( 'Curitiba' );
		$order->set_billing_state( 'PR' );
		$order->set_billing_postcode( '80010-010' );
		$order->set_billing_phone( '41999998888' );
		$order->save();
		return $order;
	}

	public function testPaymentByLinkAuthRejectionProducesZeroEgressAndZeroMutations() {
		$order = $this->createBillableOrder();
		$order->set_status( 'pending' );
		$order->update_meta_data( '_ebanx_instalments', '3' );
		$order->save();
		$order_id = $order->get_id();
		$sub      = get_user_by( 'login', 'subscriber' );
		$mgr      = get_user_by( 'login', 'manager' );

		// 1. Subscriber cannot edit order -> 0 stub calls, 0 status/meta writes.
		wp_set_current_user( $sub->ID );
		$this->assertFalse( WC_EBANX_Payment_By_Link::can_edit_order( $order ), 'Subscriber must fail can_edit_order()' );

		$_POST['create_ebanx_payment_link'] = __( 'Create EBANX Payment Link', 'woocommerce-gateway-ebanx' );
		$_POST['ebanx_instalments']         = '6';
		$_POST['woocommerce_meta_nonce']    = wp_create_nonce( 'woocommerce_save_data' );
		$_REQUEST                           = $_POST;

		do_action( 'woocommerce_process_shop_order_meta', $order_id, $order );
		$this->assertZeroStubRequests( 'Unauthorized subscriber must not call /ws/request' );
		wp_cache_flush();
		$reloaded = wc_get_order( $order_id );
		$this->assertSame( 'pending', $reloaded->get_status(), 'Unauthorized subscriber must not mutate order status' );
		$this->assertSame( '3', (string) \EBANX\Plugin\Services\WC_EBANX_Helper::get_order_meta( $order_id, '_ebanx_instalments', true ), 'Unauthorized subscriber must not overwrite _ebanx_instalments' );
		$this->assertSame( '', (string) \EBANX\Plugin\Services\WC_EBANX_Helper::get_order_meta( $order_id, '_ebanx_payment_hash', true ) );
		$this->assertSame( '', (string) \EBANX\Plugin\Services\WC_EBANX_Helper::get_order_meta( $order_id, '_ebanx_checkout_url', true ) );

		// 2. shop_manager with invalid nonce -> 0 stub calls, 0 status/meta writes.
		wp_set_current_user( $mgr->ID );
		$this->assertTrue( WC_EBANX_Payment_By_Link::can_edit_order( $order ), 'shop_manager must pass can_edit_order()' );

		$_POST['ebanx_instalments']      = '9';
		$_POST['woocommerce_meta_nonce'] = 'invalid_nonce';
		$_REQUEST                        = $_POST;

		do_action( 'woocommerce_process_shop_order_meta', $order_id, $order );
		$this->assertZeroStubRequests( 'Invalid nonce must not call /ws/request' );
		wp_cache_flush();
		$reloaded = wc_get_order( $order_id );
		$this->assertSame( 'pending', $reloaded->get_status(), 'Invalid nonce must not mutate order status' );
		$this->assertSame( '3', (string) \EBANX\Plugin\Services\WC_EBANX_Helper::get_order_meta( $order_id, '_ebanx_instalments', true ), 'Invalid nonce must not overwrite _ebanx_instalments' );
		$this->assertSame( '', (string) \EBANX\Plugin\Services\WC_EBANX_Helper::get_order_meta( $order_id, '_ebanx_payment_hash', true ) );
		$this->assertSame( '', (string) \EBANX\Plugin\Services\WC_EBANX_Helper::get_order_meta( $order_id, '_ebanx_checkout_url', true ) );

		$order->delete( true );
	}

	public function testPaymentByLinkAuthorizedSaveDedupAndHposSyncOffInvariant() {
		global $wpdb;

		$order    = $this->createBillableOrder();
		$order_id = $order->get_id();
		$mgr      = get_user_by( 'login', 'manager' );

		wp_set_current_user( $mgr->ID );
		$this->assertTrue(
			WC_EBANX_Payment_By_Link::can_edit_order( $order ),
			'shop_manager must pass can_edit_order() across Classic, pre-10.7 HPOS, and current HPOS'
		);

		$_POST['create_ebanx_payment_link'] = __( 'Create EBANX Payment Link', 'woocommerce-gateway-ebanx' );
		$_POST['woocommerce_meta_nonce']    = wp_create_nonce( 'woocommerce_save_data' );
		$_POST['ebanx_instalments']         = '3';
		$_REQUEST                           = $_POST;

		do_action( 'woocommerce_process_shop_order_meta', $order_id, $order );

		$requests = $this->getStubRequests();
		$this->assertCount( 1, $requests, 'Authorized Payment by Link save must call /ws/request once' );
		$this->assertSame( '/ws/request', $requests[0]['path'] );

		$checkout_url = \EBANX\Plugin\Services\WC_EBANX_Helper::get_order_meta( $order_id, '_ebanx_checkout_url', true );
		$hash         = \EBANX\Plugin\Services\WC_EBANX_Helper::get_order_meta( $order_id, '_ebanx_payment_hash', true );
		$this->assertContains( '/print/?hash=l3_pbl_', (string) $checkout_url );
		$this->assertContains( 'l3_pbl_', (string) $hash );

		// Re-firing the hook in the same request must be deduplicated (0 additional outbound calls).
		do_action( 'woocommerce_process_shop_order_meta', $order_id, $order );
		$this->assertCount( 1, $this->getStubRequests(), 'In-request dedup must prevent duplicate /ws/request calls' );

		// HPOS sync-off invariant: 0 _ebanx_checkout_url rows in wp_postmeta.
		if ( 'hpos' === $this->storage_mode ) {
			$postmeta_count = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s",
					$order_id,
					'_ebanx_checkout_url'
				)
			);
			$this->assertSame( 0, $postmeta_count, 'Payment by Link with HPOS sync OFF must write 0 rows to wp_postmeta' );
		}

		$order->delete( true );
	}

	public function testProcessRefundSuccessProviderFailureAndMissingHash() {
		$gateway = new WC_EBANX_Credit_Card_BR_Gateway();

		// 1. Order without _ebanx_payment_hash -> returns false, 0 outbound calls.
		$no_hash_order = wc_create_order();
		$no_hash_order->set_total( '80.00' );
		$no_hash_order->save();
		$res_missing = $gateway->process_refund( $no_hash_order->get_id(), '20.00', 'Missing hash test' );
		$this->assertFalse( $res_missing, 'Refund without payment hash must return false' );
		$this->assertZeroStubRequests( 'Missing payment hash refund must make zero outbound calls' );
		$no_hash_order->delete( true );

		// 2. Order with hash, provider returns BP-REF-7 error -> WP_Error, state preserved.
		$order = wc_create_order();
		$order->set_total( '100.00' );
		$order->set_status( 'processing' );
		$order->update_meta_data( '_ebanx_payment_hash', '99998888777766665555444433332222' );
		$order->save();
		$order_id = $order->get_id();

		$this->setStubScenario(
			array(
				'/ws/refund' => array(
					'status'         => 'ERROR',
					'status_code'    => 'BP-REF-7',
					'status_message' => 'Payment is not confirmed',
				),
			)
		);
		$err = $gateway->process_refund( $order_id, '25.00', 'Not confirmed yet' );
		$this->assertTrue( is_wp_error( $err ), 'Provider refund error must return WP_Error' );
		$this->assertSame( 'ebanx_process_refund_error', $err->get_error_code() );
		$this->assertSame( '', (string) \EBANX\Plugin\Services\WC_EBANX_Helper::get_order_meta( $order_id, '_ebanx_payment_refunds', true ) );

		// 3. Partial refund success -> calls /ws/refund with exact hash & amount, persists refund metadata.
		$this->clearStubScenario();
		$this->resetStubLog();
		$ok = $gateway->process_refund( $order_id, '40.00', 'Partial refund L3' );
		$this->assertTrue( $ok, 'Successful refund must return true' );

		$requests = $this->getStubRequests();
		$this->assertCount( 1, $requests );
		$this->assertSame( '/ws/refund', $requests[0]['path'] );
		$this->assertSame( '99998888777766665555444433332222', $requests[0]['query']['hash'] );
		$this->assertSame( '40.00', $requests[0]['query']['amount'] );

		$saved_refunds = \EBANX\Plugin\Services\WC_EBANX_Helper::get_order_meta( $order_id, '_ebanx_payment_refunds', true );
		$this->assertTrue( is_array( $saved_refunds ) && 1 === count( $saved_refunds ), 'Refund metadata must be persisted via Order CRUD' );
		$this->assertSame( 9001, (int) $saved_refunds[0]['id'] );

		$order->delete( true );
	}
}
