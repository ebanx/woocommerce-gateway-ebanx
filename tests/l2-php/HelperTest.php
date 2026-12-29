<?php

use EBANX\Plugin\Services\WC_EBANX_Helper;

class HelperTest extends EBANX_L2_TestCase {
	public function setUp() {
		EBANX_L2_WP_State::reset();
	}

	public function testFlattenFlattensNestedArrays() {
		$flat = WC_EBANX_Helper::flatten( array( 'a', array( 'b', array( 'c', 'd' ) ), 'e' ) );
		$this->assertSame( array( 'a', 'b', 'c', 'd', 'e' ), $flat );
	}

	public function testSplitStreetParsesAddressAndFallsBackWhenNoNumber() {
		$parsed = WC_EBANX_Helper::split_street( 'Rua Marechal Deodoro, 630, Apt 10' );
		$this->assertSame( 'Rua Marechal Deodoro', trim( $parsed['streetName'] ) );
		$this->assertSame( '630', $parsed['houseNumber'] );
		$this->assertSame( 'Apt 10', trim( $parsed['additionToAddress'] ) );

		$no_number = WC_EBANX_Helper::split_street( 'Avenida Sem Numero' );
		$this->assertSame( 'Avenida Sem Numero', $no_number['streetName'] );
		$this->assertSame( '', $no_number['houseNumber'] );
	}

	public function testGetOrderMetaPrefersOrderCrudAndRespectsExplicitEmptyMeta() {
		$order = new WC_Order( 42, array( '_ebanx_payment_hash' => 'hash_hpos' ) );
		EBANX_L2_WP_State::$post_types[42] = 'shop_order_placehold';
		EBANX_L2_WP_State::$post_meta[42]  = array( '_ebanx_payment_hash' => 'stale_legacy_hash' );

		$this->assertSame( 'hash_hpos', WC_EBANX_Helper::get_order_meta( $order, '_ebanx_payment_hash' ) );

		// Explicit empty string in Order CRUD must override stale legacy postmeta (meta_exists precedence).
		$cleared = new WC_Order( 43, array( '_ebanx_payment_hash' => '' ) );
		EBANX_L2_WP_State::$post_types[43] = 'shop_order';
		EBANX_L2_WP_State::$post_meta[43]  = array( '_ebanx_payment_hash' => 'stale_legacy_hash' );

		$this->assertSame( '', WC_EBANX_Helper::get_order_meta( $cleared, '_ebanx_payment_hash' ) );
	}

	public function testGetOrderMetaLegacyFallbackRestrictedToOrderPostTypes() {
		// Pre-migration order with metadata only in wp_postmeta.
		$legacy_order = new WC_Order( 50, array() );
		EBANX_L2_WP_State::$post_types[50] = 'shop_order';
		EBANX_L2_WP_State::$post_meta[50]  = array( '_ebanx_payment_hash' => 'legacy_hash_50' );
		$this->assertSame( 'legacy_hash_50', WC_EBANX_Helper::get_order_meta( $legacy_order, '_ebanx_payment_hash' ) );

		// HPOS order whose numeric ID collides with an unrelated wp_posts row (post/page/product).
		$hpos_order = new WC_Order( 60, array() );
		EBANX_L2_WP_State::$post_types[60] = 'post';
		EBANX_L2_WP_State::$post_meta[60]  = array( '_ebanx_payment_hash' => 'unrelated_post_leak' );
		$this->assertSame( '', WC_EBANX_Helper::get_order_meta( $hpos_order, '_ebanx_payment_hash' ) );
	}

	public function testGetOrderIdByMetaKeyRestrictsLegacyFallbackToOrderTypesAndIncludesTrash() {
		$legacy_order = new WC_Order( 77, array() );
		EBANX_L2_WP_State::$orders[77]        = $legacy_order;
		EBANX_L2_WP_State::$post_types[77]    = 'shop_order_placehold';
		EBANX_L2_WP_State::$post_meta[77]     = array( '_ebanx_payment_hash' => 'hash_77' );
		EBANX_L2_WP_State::$get_posts_results = array( 77 );

		$found = WC_EBANX_Helper::get_order_id_by_meta_key_and_value( '_ebanx_payment_hash', 'hash_77' );
		$this->assertSame( 77, $found );
		$this->assertSame( 1, count( EBANX_L2_WP_State::$get_posts_calls ) );

		$query_args = EBANX_L2_WP_State::$get_posts_calls[0];
		$this->assertSame( array( 'shop_order', 'shop_order_placehold' ), $query_args['post_type'] );
		$this->assertTrue( in_array( 'trash', $query_args['post_status'], true ), 'Legacy lookup must include trash status' );
	}

	public function testGetOrderIdByMetaKeyUsesWcGetOrdersFirst() {
		$hpos_order = new WC_Order( 88, array( '_ebanx_payment_hash' => 'hash_88' ) );
		EBANX_L2_WP_State::$orders[88]            = $hpos_order;
		EBANX_L2_WP_State::$wc_get_orders_results = array( 88 );

		$found = WC_EBANX_Helper::get_order_id_by_meta_key_and_value( '_ebanx_payment_hash', 'hash_88' );
		$this->assertSame( 88, $found );
		$this->assertSame( 1, count( EBANX_L2_WP_State::$wc_get_orders_calls ) );
		$this->assertSame( 0, count( EBANX_L2_WP_State::$get_posts_calls ), 'Must not hit legacy get_posts when wc_get_orders matches' );
	}
}
