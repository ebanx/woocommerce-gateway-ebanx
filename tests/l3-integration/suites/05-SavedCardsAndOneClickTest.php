<?php

class SavedCardsAndOneClickTest extends EBANX_L3_Test_Case {
	private $cookie_jars = array();
	private $cleanup_ids = array();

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
		foreach ( $this->cleanup_ids as $item ) {
			if ( 'post' === $item['type'] ) {
				wp_delete_post( $item['id'], true );
			} elseif ( $obj = ( 'order' === $item['type'] ? wc_get_order( $item['id'] ) : wc_get_product( $item['id'] ) ) ) {
				$obj->delete( true );
			}
		}
		$this->cleanup_ids = array();
		wp_set_current_user( 0 );
	}

	private function loginAs( $username, $password ) {
		$jar                 = tempnam( sys_get_temp_dir(), 'ebanx_l3_cookie_' );
		$this->cookie_jars[] = $jar;
		$this->httpRequest( 'GET', '/wp-login.php', array( 'cookie_jar' => $jar ) );
		$res = $this->httpRequest( 'POST', '/wp-login.php', array( 'cookie_jar' => $jar, 'follow_redirects' => false, 'body' => array( 'log' => $username, 'pwd' => $password, 'wp-submit' => 'Log In', 'testcookie' => '1' ) ) );
		$this->assertSame( 302, $res['status'] );
		return $jar;
	}

	private function createHttpNonce( $user_id, $cookie_jar, $action ) {
		$token = '';
		if ( file_exists( $cookie_jar ) && preg_match( '/wordpress_logged_in_[^\t]+\t([^\r\n]+)/', file_get_contents( $cookie_jar ), $m ) ) {
			$parts = explode( '|', urldecode( trim( $m[1] ) ) );
			$token = isset( $parts[2] ) ? $parts[2] : '';
		}
		return substr( wp_hash( wp_nonce_tick() . '|' . $action . '|' . (int) $user_id . '|' . $token, 'nonce' ), -12, 10 );
	}

	private function makeCard( $brand, $token, $masked ) {
		return (object) array( 'brand' => $brand, 'token' => $token, 'masked_number' => $masked );
	}

	public function testMyAccountSavedCardsAuthNonceAndCrud() {
		$customer   = get_user_by( 'login', 'customer' );
		$subscriber = get_user_by( 'login', 'subscriber' );
		$page_id = wc_get_page_id( 'myaccount' );
		if ( $page_id <= 0 ) {
			$page_id = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'My Account', 'post_content' => '[woocommerce_my_account]' ) );
			update_option( 'woocommerce_myaccount_page_id', $page_id );
			$this->cleanup_ids[] = array( 'type' => 'post', 'id' => $page_id );
			wp_cache_flush();
		}
		$path = '/?page_id=' . $page_id . '&ebanx-saved-cards';

		update_user_meta( $customer->ID, '_ebanx_credit_card_token', array( $this->makeCard( 'visa', 'tok_l3_ma_visa', '411111xxxxxx1111' ), $this->makeCard( 'mastercard', 'tok_l3_ma_mc2', '223357xxxxxx1234' ) ) );
		update_user_meta( $subscriber->ID, '_ebanx_credit_card_token', array( $this->makeCard( 'visa', 'tok_l3_sub_visa', '422222xxxxxx2222' ) ) );

		$guest = $this->httpRequest( 'GET', $path );
		$this->assertTrue( false === strpos( $guest['body'], '411111xxxxxx1111' ) && false === strpos( $guest['body'], '223357xxxxxx1234' ) );

		$cust_jar = $this->loginAs( 'customer', 'ebanx-l3-customer-pass' );
		$sub_jar  = $this->loginAs( 'subscriber', 'ebanx-l3-sub-pass' );
		$view     = $this->httpRequest( 'GET', $path, array( 'cookie_jar' => $cust_jar ) );
		$this->assertSame( 200, $view['status'] );
		$this->assertContains( '411111xxxxxx1111', $view['body'] );
		$this->assertContains( '223357xxxxxx1234', $view['body'] );
		$this->assertContains( 'ebanx_delete_cards_nonce', $view['body'] );
		$this->assertTrue( false === strpos( $view['body'], '422222xxxxxx2222' ) );

		$cust_nonce = $this->createHttpNonce( $customer->ID, $cust_jar, 'ebanx_delete_saved_cards' );
		$this->httpRequest( 'GET', $path . '&credit-card-delete[]=411111xxxxxx1111&ebanx_delete_cards_nonce=' . $cust_nonce, array( 'cookie_jar' => $cust_jar ) );
		wp_cache_flush();
		$this->assertCount( 2, get_user_meta( $customer->ID, '_ebanx_credit_card_token', true ) );

		$this->httpRequest( 'POST', $path, array( 'cookie_jar' => $cust_jar, 'body' => array( 'credit-card-delete' => array( '411111xxxxxx1111' ), 'ebanx_delete_cards_nonce' => 'badnonce' ) ) );
		wp_cache_flush();
		$this->assertCount( 2, get_user_meta( $customer->ID, '_ebanx_credit_card_token', true ) );

		$sub_nonce = $this->createHttpNonce( $subscriber->ID, $sub_jar, 'ebanx_delete_saved_cards' );
		$this->httpRequest( 'POST', $path, array( 'cookie_jar' => $sub_jar, 'body' => array( 'credit-card-delete' => array( '411111xxxxxx1111' ), 'ebanx_delete_cards_nonce' => $sub_nonce ) ) );
		wp_cache_flush();
		$this->assertCount( 2, get_user_meta( $customer->ID, '_ebanx_credit_card_token', true ) );
		$this->assertCount( 1, get_user_meta( $subscriber->ID, '_ebanx_credit_card_token', true ) );

		$del = $this->httpRequest( 'POST', $path, array( 'cookie_jar' => $cust_jar, 'body' => array( 'credit-card-delete' => array( '411111xxxxxx1111' ), 'ebanx_delete_cards_nonce' => $cust_nonce ) ) );
		$this->assertSame( 200, $del['status'] );
		$this->assertTrue( false === strpos( $del['body'], '411111xxxxxx1111' ) );
		$this->assertContains( '223357xxxxxx1234', $del['body'] );
		wp_cache_flush();
		$remaining = get_user_meta( $customer->ID, '_ebanx_credit_card_token', true );
		$this->assertCount( 1, $remaining );
		$this->assertFalse( isset( $remaining[0] ) );
		$this->assertSame( '223357xxxxxx1234', reset( $remaining )->masked_number );
		$this->assertZeroStubRequests();

		delete_user_meta( $customer->ID, '_ebanx_credit_card_token' );
		delete_user_meta( $subscriber->ID, '_ebanx_credit_card_token' );
	}

	public function testOneClickAuthNonceTokenOwnershipAndCheckoutFlow() {
		global $wpdb;

		$customer   = get_user_by( 'login', 'customer' );
		$subscriber = get_user_by( 'login', 'subscriber' );
		$meta       = array( 'billing_country' => 'BR', 'billing_email' => 'customer@ebanx-l3.local', 'billing_first_name' => 'Ana', 'billing_last_name' => 'Costa', 'billing_address_1' => 'Rua XV de Novembro, 100', 'billing_city' => 'Curitiba', 'billing_state' => 'PR', 'billing_postcode' => '80020-310', 'billing_phone' => '41999997777', '_ebanx_billing_brazil_document' => '39053344705', '_ebanx_credit_card_token' => array( $this->makeCard( 'mastercard', 'tok_l3_oneclick_mc2', '223357xxxxxx1234' ) ) );
		foreach ( $meta as $k => $v ) {
			update_user_meta( $customer->ID, $k, $v );
		}
		$sub_meta = array( 'billing_country' => 'BR', 'billing_email' => '', '_ebanx_billing_brazil_document' => '39053344705', '_ebanx_credit_card_token' => array( $this->makeCard( 'mastercard', 'tok_l3_subscriber_foreign_mc2', '223357xxxxxx9999' ) ) );
		foreach ( $sub_meta as $k => $v ) {
			update_user_meta( $subscriber->ID, $k, $v );
		}

		$product = new WC_Product_Simple();
		$product->set_name( 'L3 One-Click Item' );
		$product->set_regular_price( '99.50' );
		$product->set_price( '99.50' );
		$product->set_status( 'publish' );
		$product_id          = $product->save();
		$this->cleanup_ids[] = array( 'type' => 'product', 'id' => $product_id );
		$product_parts       = parse_url( get_permalink( $product_id ) );
		$product_path        = ( isset( $product_parts['path'] ) ? $product_parts['path'] : '/' ) . ( isset( $product_parts['query'] ) ? '?' . $product_parts['query'] : '' );

		$guest_page = $this->httpRequest( 'GET', $product_path );
		$this->assertSame( 200, $guest_page['status'] );
		$this->assertTrue( false === strpos( $guest_page['body'], 'ebanx-one-click-form' ) );

		$sub_jar  = $this->loginAs( 'subscriber', 'ebanx-l3-sub-pass' );
		$sub_page = $this->httpRequest( 'GET', $product_path, array( 'cookie_jar' => $sub_jar ) );
		$this->assertSame( 200, $sub_page['status'] );
		$this->assertTrue( false === strpos( $sub_page['body'], 'ebanx-one-click-form' ) );

		$cust_jar  = $this->loginAs( 'customer', 'ebanx-l3-customer-pass' );
		$cust_page = $this->httpRequest( 'GET', $product_path, array( 'cookie_jar' => $cust_jar ) );
		$this->assertSame( 200, $cust_page['status'] );
		$this->assertContains( 'ebanx-one-click-form', $cust_page['body'] );
		$this->assertTrue( 1 === preg_match( '/<form[^>]+id=["\']ebanx-one-click-form["\'][^>]+action=["\']([^"\']+)["\']/', $cust_page['body'], $action_m ) );
		$this->assertTrue( 1 === preg_match( '/name=["\']ebanx-nonce["\'][^>]+value=["\']([^"\']+)["\']/', $cust_page['body'], $nonce_m ) );
		$form_action_parts = parse_url( html_entity_decode( $action_m[1], ENT_QUOTES, 'UTF-8' ) );
		$form_action_path  = ( isset( $form_action_parts['path'] ) ? $form_action_parts['path'] : '/' ) . ( isset( $form_action_parts['query'] ) ? '?' . $form_action_parts['query'] : '' );
		$valid_nonce       = $nonce_m[1];
		$this->resetStubLog();

		$before_all_ids = wc_get_orders( array( 'limit' => -1, 'return' => 'ids' ) );
		$base_body      = array( 'ebanx-action' => WC_EBANX_One_Click::CREATE_ORDER_ACTION, 'ebanx-nonce' => $valid_nonce, 'ebanx-product-id' => (string) $product_id, 'ebanx-cart-total' => '99.50', 'ebanx-one-click-token' => 'tok_l3_oneclick_mc2', 'ebanx-one-click-cvv' => '123', 'ebanx-credit-card-installments' => '1' );

		$get_sep = false === strpos( $form_action_path, '?' ) ? '?' : '&';
		$get_res = $this->httpRequest( 'GET', $form_action_path . $get_sep . http_build_query( $base_body ), array( 'cookie_jar' => $cust_jar, 'follow_redirects' => false ) );
		$this->assertTrue( 302 !== $get_res['status'] || false === strpos( isset( $get_res['headers']['location'] ) ? $get_res['headers']['location'] : '', 'order-received' ) );
		$this->assertZeroStubRequests();
		wp_cache_flush();
		$this->assertSame( count( $before_all_ids ), count( wc_get_orders( array( 'limit' => -1, 'return' => 'ids' ) ) ) );

		$rejected_cases = array(
			array( 'jar' => null, 'body' => $base_body ),
			array( 'jar' => $cust_jar, 'body' => array_merge( $base_body, array( 'ebanx-nonce' => 'badnonce' ) ) ),
			array( 'jar' => $cust_jar, 'body' => array_merge( $base_body, array( 'ebanx-one-click-token' => 'tok_l3_unknown_nonexistent' ) ) ),
			array( 'jar' => $cust_jar, 'body' => array_merge( $base_body, array( 'ebanx-one-click-token' => 'tok_l3_subscriber_foreign_mc2' ) ) ),
		);
		foreach ( $rejected_cases as $case ) {
			$opts = array( 'body' => $case['body'], 'follow_redirects' => false );
			if ( $case['jar'] ) {
				$opts['cookie_jar'] = $case['jar'];
			}
			$res = $this->httpRequest( 'POST', $form_action_path, $opts );
			$this->assertTrue( 302 !== $res['status'] || false === strpos( isset( $res['headers']['location'] ) ? $res['headers']['location'] : '', 'order-received' ) );
			$this->assertZeroStubRequests();
			wp_cache_flush();
			$this->assertSame( count( $before_all_ids ), count( wc_get_orders( array( 'limit' => -1, 'return' => 'ids' ) ) ) );
		}

		$ok = $this->httpRequest( 'POST', $form_action_path, array( 'cookie_jar' => $cust_jar, 'body' => $base_body, 'follow_redirects' => false ) );
		$this->assertSame( 302, $ok['status'] );
		$this->assertContains( 'order-received', isset( $ok['headers']['location'] ) ? $ok['headers']['location'] : '' );
		$reqs    = $this->getStubRequests();
		$this->assertCount( 1, $reqs );
		$payment = isset( $reqs[0]['body']['payment'] ) && is_array( $reqs[0]['body']['payment'] ) ? $reqs[0]['body']['payment'] : array();
		$this->assertSame( 'POST', $reqs[0]['method'] );
		$this->assertSame( '/ws/direct', $reqs[0]['path'] );
		$this->assertSame( 'mastercard', isset( $payment['payment_type_code'] ) ? $payment['payment_type_code'] : null );
		$this->assertSame( 'BRL', isset( $payment['currency_code'] ) ? $payment['currency_code'] : null );
		$this->assertSame( 99.5, isset( $payment['amount_total'] ) ? (float) $payment['amount_total'] : null );
		$this->assertSame( 'tok_l3_oneclick_mc2', isset( $payment['creditcard']['token'] ) ? $payment['creditcard']['token'] : null );

		wp_cache_flush();
		$after_ids = array_values( array_diff( wc_get_orders( array( 'limit' => -1, 'return' => 'ids' ) ), $before_all_ids ) );
		$this->assertCount( 1, $after_ids );
		$order_id            = (int) $after_ids[0];
		$this->cleanup_ids[] = array( 'type' => 'order', 'id' => $order_id );
		$order               = wc_get_order( $order_id );
		$this->assertSame( (int) $customer->ID, (int) $order->get_customer_id() );
		$this->assertTrue( in_array( $order->get_status(), array( 'processing', 'completed' ), true ) );
		$this->assertTrue( '' !== (string) \EBANX\Plugin\Services\WC_EBANX_Helper::get_order_meta( $order_id, '_ebanx_payment_hash', true ) );
		if ( 'yes' === get_option( 'woocommerce_custom_orders_table_enabled' ) && 'yes' !== get_option( 'woocommerce_custom_orders_table_data_sync_enabled' ) ) {
			$this->assertSame( 0, (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s", $order_id, '_ebanx_payment_hash' ) ) );
		}

		$this->resetStubLog();
		$this->setStubScenario( array( '/ws/direct' => array( 'status' => 'ERROR', 'status_code' => 'BP-DR-51', 'status_message' => 'Declined' ) ) );
		$declined = $this->httpRequest( 'POST', $form_action_path, array( 'cookie_jar' => $cust_jar, 'body' => $base_body, 'follow_redirects' => false ) );
		$this->assertSame( 200, $declined['status'] );
		$this->assertCount( 1, $this->getStubRequests() );
		wp_cache_flush();
		$declined_ids = array_values( array_diff( wc_get_orders( array( 'limit' => -1, 'return' => 'ids' ) ), array_merge( $before_all_ids, $after_ids ) ) );
		$this->assertCount( 1, $declined_ids );
		$this->cleanup_ids[] = array( 'type' => 'order', 'id' => (int) $declined_ids[0] );
		$declined_order      = wc_get_order( $declined_ids[0] );
		$this->assertSame( 'failed', $declined_order->get_status() );
		$this->assertSame( '', (string) \EBANX\Plugin\Services\WC_EBANX_Helper::get_order_meta( (int) $declined_ids[0], '_ebanx_payment_hash', true ) );

		foreach ( array_keys( $meta ) as $k ) {
			delete_user_meta( $customer->ID, $k );
		}
		foreach ( array_keys( $sub_meta ) as $k ) {
			delete_user_meta( $subscriber->ID, $k );
		}
	}
}
