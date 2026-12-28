<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use EBANX\Plugin\Services\WC_EBANX_Constants;
use EBANX\Plugin\Services\WC_EBANX_Helper;
use EBANX\Plugin\Services\WC_EBANX_Api;
use EBANX\Plugin\Services\WC_EBANX_Capture_Payment;

/**
 * Class WC_EBANX_Api_Controller
 */
class WC_EBANX_Api_Controller {

	/**
	 *
	 * @var WC_EBANX_Global_Gateway
	 */
	private $config;

	/**
	 * Construct the controller with our config object
	 *
	 * @param WC_EBANX_Global_Gateway $config
	 */
	public function __construct( WC_EBANX_Global_Gateway $config ) {
		$this->config = $config;
	}

	/**
	 * Responds that the plugin is installed
	 *
	 * @return void
	 */
	public function dashboard_check() {
		echo json_encode(
			array(
				'ebanx'   => true,
				'version' => WC_EBANX::get_plugin_version(),
			)
		);
	}

	/**
	 * Responds that the plugin logs
	 *
	 * @return void
	 * @throws Exception Throws missing param message.
	 */
	public function retrieve_logs() {
		header( 'Content-Type: application/json' );

		$live_key    = isset( $this->config->settings['live_private_key'] ) ? $this->config->settings['live_private_key'] : '';
		$sandbox_key = isset( $this->config->settings['sandbox_private_key'] ) ? $this->config->settings['sandbox_private_key'] : '';
		$request_key = WC_EBANX_Request::has( 'integration_key' ) ? WC_EBANX_Request::read( 'integration_key' ) : '';

		if ( empty( $request_key )
			|| ( $request_key !== $live_key
			&& $request_key !== $sandbox_key ) ) {
			die( json_encode( [] ) );
		}

		$where = "integration_key = '" . WC_EBANX_Request::read( 'integration_key' ) . "'";
		$logs  = WC_EBANX_Database::select( 'logs', $where );

		WC_EBANX_Database::truncate( 'logs', $where );

		die( json_encode( $logs ) );
	}

	/**
	 * Captures a credit card payment made while auto capture was disabled
	 *
	 * @param int $order_id
	 *
	 * @return void
	 */
	public function capture_payment( $order_id ) {
		$order_id  = absint( $order_id );
		$raw_nonce = WC_EBANX_Request::read( '_wpnonce', '' );
		$nonce     = is_string( $raw_nonce ) ? sanitize_text_field( wp_unslash( $raw_nonce ) ) : '';

		if ( $order_id <= 0
			|| ! current_user_can( 'manage_woocommerce' )
			|| ! wp_verify_nonce( $nonce, 'ebanx_capture_payment_' . $order_id )
		) {
			WC_EBANX_Helper::safe_redirect( get_site_url() );
			return;
		}

		WC_EBANX_Capture_Payment::capture_payment( $order_id );

		WC_EBANX_Helper::safe_redirect( $this->get_admin_order_url( $order_id ) );
	}

	/**
	 *
	 * @param int $order_id
	 *
	 * @return String
	 */
	public function get_admin_order_url( $order_id ) {
		$order = wc_get_order( absint( $order_id ) );

		if ( $order instanceof WC_Order ) {
			return $order->get_edit_order_url();
		}

		return admin_url( 'post.php?post=' . absint( $order_id ) . '&action=edit' );
	}

	/**
	 * Cancels an open cash payment order with "On hold" status
	 *
	 * @param int    $order_id
	 * @param string $user_id
	 *
	 * @return void
	 */
	public function cancel_order( $order_id, $user_id ) {
		$order_id        = absint( $order_id );
		$user_id         = absint( $user_id );
		$current_user_id = (int) get_current_user_id();
		$raw_nonce       = WC_EBANX_Request::read( '_wpnonce', '' );
		$nonce           = is_string( $raw_nonce ) ? sanitize_text_field( wp_unslash( $raw_nonce ) ) : '';

		if ( $order_id <= 0
			|| $current_user_id <= 0
			|| $current_user_id !== $user_id
			|| ! wp_verify_nonce( $nonce, 'ebanx_cancel_order_' . $order_id )
		) {
			WC_EBANX_Helper::safe_redirect( get_site_url() );
			return;
		}

		$order = wc_get_order( $order_id );

		if ( ! $order instanceof WC_Order
			|| (int) $order->get_user_id() !== $current_user_id
			|| $order->get_status() !== 'on-hold'
			|| ! in_array( $order->get_payment_method(), WC_EBANX_Constants::$cash_payment_gateways_code, true )
		) {
			WC_EBANX_Helper::safe_redirect( get_site_url() );
			return;
		}

		$hash = $order->get_meta( '_ebanx_payment_hash', true );

		if ( empty( $hash ) ) {
			WC_EBANX_Helper::safe_redirect( get_site_url() );
			return;
		}

		$ebanx = ( new WC_EBANX_Api( $this->config ) )->ebanx();

		try {
			$response = $ebanx->cancelPayment()->request( $hash );

			WC_EBANX_Cancel_Logger::persist(
				[
					'paymentHash' => $hash,
					'$response'   => $response,
				]
			);

			if ( 'SUCCESS' === $response['status'] ) {
				$order->update_status( 'cancelled', __( 'EBANX: Cancelled by customer', 'woocommerce-gateway-ebanx' ) );
			}

			WC_EBANX_Helper::safe_redirect( $order->get_view_order_url() );

		} catch ( Exception $e ) {
			$message = $e->getMessage();
			WC_EBANX::log( "EBANX Error: $message" );

			wc_add_notice( $message, 'error' );
			WC_EBANX_Helper::safe_redirect( get_site_url() );
		}
	}

	/**
	 * Gets the banking ticket HTML by cUrl with url fopen fallback
	 *
	 * @param string $hash
	 *
	 * @return void
	 */
	public function order_received( $hash ) {
		if ( ! is_string( $hash ) || 1 !== preg_match( '/^[a-fA-F0-9]{16,128}$/', trim( $hash ) ) ) {
			wp_die( '', 400 );
		}

		$hash  = trim( $hash );
		$order = $this->find_order_by_payment_hash( $hash );

		if ( ! $order instanceof WC_Order ) {
			wp_die( '', 404 );
		}

		$current_user_id = (int) get_current_user_id();
		$raw_order_key   = WC_EBANX_Request::read( 'order_key', '' );
		$order_key       = is_string( $raw_order_key ) ? sanitize_text_field( wp_unslash( $raw_order_key ) ) : '';
		$is_owner        = $current_user_id > 0 && (int) $order->get_user_id() === $current_user_id;
		$has_valid_key   = '' !== $order_key && hash_equals( (string) $order->get_order_key(), $order_key );

		if ( ! $is_owner && ! $has_valid_key && ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( '', 403 );
		}

		$ebanx       = ( new WC_EBANX_Api( $this->config ) )->ebanx();
		$ticket_html = $ebanx->getTicketHtml( $hash );

		if ( ! is_string( $ticket_html ) || '' === $ticket_html ) {
			wp_die( '', 404 );
		}

		if ( ! headers_sent() ) {
			$frame_ancestors = array( "'self'" );
			if ( function_exists( 'home_url' ) ) {
				$home_parts = function_exists( 'wp_parse_url' ) ? wp_parse_url( home_url() ) : parse_url( home_url() );
				if ( is_array( $home_parts ) && ! empty( $home_parts['scheme'] ) && ! empty( $home_parts['host'] ) ) {
					$home_origin = $home_parts['scheme'] . '://' . $home_parts['host'];
					if ( ! empty( $home_parts['port'] ) ) {
						$home_origin .= ':' . (int) $home_parts['port'];
					}
					$frame_ancestors[] = $home_origin;
				}
			}

			header( 'Cache-Control: private, no-store, no-cache, must-revalidate' );
			header( 'Pragma: no-cache' );
			header( 'Referrer-Policy: no-referrer' );
			header( 'X-Content-Type-Options: nosniff' );
			header( "Content-Security-Policy: default-src 'self' https://print.ebanx.com https://sandbox.ebanx.com https://print.ebanxpay.com https://sandbox.ebanxpay.com data: 'unsafe-inline'; script-src 'none'; object-src 'none'; base-uri 'none'; frame-ancestors " . implode( ' ', $frame_ancestors ) );
		}

		$allowed_protocols = array_merge( wp_allowed_protocols(), array( 'data' ) );
		echo wp_kses( $ticket_html, self::get_ticket_allowed_html(), $allowed_protocols );
	}

	/**
	 * Resolves a WooCommerce order matching the given EBANX payment hash.
	 *
	 * @param string $hash
	 *
	 * @return WC_Order|null
	 */
	private function find_order_by_payment_hash( $hash ) {
		$order_id = WC_EBANX_Helper::get_post_id_by_meta_key_and_value( '_ebanx_payment_hash', $hash );
		if ( ! empty( $order_id ) ) {
			$order = wc_get_order( absint( $order_id ) );
			if ( $order instanceof WC_Order ) {
				$order_hash = (string) $order->get_meta( '_ebanx_payment_hash', true );
				$post_hash  = function_exists( 'get_post_meta' ) ? (string) get_post_meta( $order->get_id(), '_ebanx_payment_hash', true ) : '';
				if ( $order_hash === $hash || $post_hash === $hash ) {
					return $order;
				}
			}
		}

		if ( function_exists( 'wc_get_orders' ) ) {
			$orders = wc_get_orders(
				array(
					'limit'      => 1,
					'meta_query' => array(
						array(
							'key'     => '_ebanx_payment_hash',
							'value'   => $hash,
							'compare' => '=',
						),
					),
				)
			);
			if ( is_array( $orders ) && ! empty( $orders ) && $orders[0] instanceof WC_Order
				&& (string) $orders[0]->get_meta( '_ebanx_payment_hash', true ) === $hash
			) {
				return $orders[0];
			}
		}

		return null;
	}

	/**
	 * Allowed HTML tags and attributes for rendering EBANX voucher/ticket iframes.
	 *
	 * @return array
	 */
	private static function get_ticket_allowed_html() {
		$allowed = wp_kses_allowed_html( 'post' );

		$voucher_tags = array(
			'html'     => array( 'lang' => true ),
			'head'     => array(),
			'meta'     => array(
				'charset' => true,
				'name'    => true,
				'content' => true,
			),
			'title'    => array(),
			'style'    => array(
				'type'  => true,
				'media' => true,
			),
			'link'     => array(
				'rel'   => true,
				'type'  => true,
				'href'  => true,
				'media' => true,
			),
			'body'     => array(
				'class' => true,
				'id'    => true,
				'style' => true,
			),
			'svg'      => array(
				'xmlns'   => true,
				'width'   => true,
				'height'  => true,
				'viewbox' => true,
				'class'   => true,
				'style'   => true,
			),
			'g'        => array(
				'fill'      => true,
				'stroke'    => true,
				'transform' => true,
			),
			'path'     => array(
				'd'      => true,
				'fill'   => true,
				'stroke' => true,
			),
			'rect'     => array(
				'x'      => true,
				'y'      => true,
				'width'  => true,
				'height' => true,
				'fill'   => true,
			),
			'line'     => array(
				'x1'     => true,
				'y1'     => true,
				'x2'     => true,
				'y2'     => true,
				'stroke' => true,
			),
			'polygon'  => array(
				'points' => true,
				'fill'   => true,
			),
			'polyline' => array(
				'points' => true,
				'fill'   => true,
				'stroke' => true,
			),
			'circle'   => array(
				'cx'   => true,
				'cy'   => true,
				'r'    => true,
				'fill' => true,
			),
		);

		return array_merge( $allowed, $voucher_tags );
	}

	/**
	 * Get list of plugin check
	 *
	 * @return void
	 */
	public function plugin_check() {
		$list = WC_EBANX_Helper::plugin_check( $this->config );

		echo json_encode(
			$list
		);
	}
}
