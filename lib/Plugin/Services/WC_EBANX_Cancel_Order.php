<?php

namespace EBANX\Plugin\Services;

/**
 * Class WC_EBANX_Cancel_Order
 */
class WC_EBANX_Cancel_Order {
	/**
	 *
	 * @param array    $actions
	 * @param WC_Order $order
	 *
	 * @return array
	 */
	public static function add_my_account_cancel_order_action( $actions, $order ) {
		if ( 'on-hold' !== $order->get_status() || ! in_array( $order->get_payment_method(), WC_EBANX_Constants::$cash_payment_gateways_code, true ) ) {
			return $actions;
		}

		$actions['cancel'] = array(
			'url'  => self::get_cancel_button_url( $order ),
			'name' => __( 'Cancel', 'woocommerce-gateway-ebanx' ),
		);
		return $actions;
	}

	/**
	 *
	 * @param WC_Order $order
	 *
	 * @return string
	 */
	private static function get_cancel_button_url( $order ) {
		return wp_nonce_url(
			get_site_url() . '?ebanx=cancel-order&user_id=' . $order->get_user_id() . '&order_id=' . $order->get_id(),
			'ebanx_cancel_order_' . $order->get_id()
		);
	}
}
