<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Ebanx\Benjamin\Models\Address;
use Ebanx\Benjamin\Models\Country;
use Ebanx\Benjamin\Models\Person;
use Ebanx\Benjamin\Models\Request;
use EBANX\Plugin\Services\WC_EBANX_Constants;
use EBANX\Plugin\Services\WC_EBANX_Helper;
use EBANX\Plugin\Services\WC_EBANX_Payment_Validator;
use EBANX\Plugin\Services\WC_EBANX_Api;
use EBANX\Plugin\Services\WC_EBANX_Flash;

/**
 * Class WC_EBANX_Payment_By_Link
 */
class WC_EBANX_Payment_By_Link {

	/**
	 *
	 * @var array
	 */
	private static $errors = array();

	/**
	 *
	 * @var int
	 */
	private static $post_id;

	/**
	 *
	 * @var boolean|WC_Order|WC_Refund
	 */
	private static $order;

	/**
	 *
	 * @var WC_EBANX_Global_Gateway
	 */
	private static $configs;

	/**
	 *
	 * @var WC_EBANX_Payment_Validator
	 */
	private static $validator;

	/**
	 * The core method. It uses the other methods to create a payment link
	 *
	 * @param  int $post_id The post id.
	 * @return void
	 */
	public static function create( $post_id ) {
		self::$post_id = $post_id;
		self::$order   = wc_get_order( $post_id );

		if ( ! self::can_create_payment() ) {
			return;
		}

		self::$configs   = new WC_EBANX_Global_Gateway();
		self::$validator = new WC_EBANX_Payment_Validator( self::$order );

		if ( self::$validator->validate() ) {
			self::$errors = array_merge( self::$errors, self::$validator->get_errors() );
			self::send_errors();
			return;
		}

		$response = self::send_request();
		if ( ! is_array( $response ) || ! isset( $response['status'] ) || 'SUCCESS' !== $response['status'] ) {
			if ( is_array( $response ) ) {
				self::add_error( self::get_error_message( $response ) );
				self::send_errors();
			}
			return;
		}

		self::post_request( $response['payment']['hash'], $response['redirect_url'] );
	}

	/**
	 * Checks object-level order edit authorization and excludes autosaves/revisions.
	 *
	 * @param WC_Order|int $order Order instance or order ID.
	 * @return bool
	 */
	public static function can_edit_order( $order ) {
		if ( is_numeric( $order ) && function_exists( 'wc_get_order' ) ) {
			$order = wc_get_order( absint( $order ) );
		}

		if ( ! $order instanceof WC_Order ) {
			return false;
		}

		$order_id = $order->get_id();
		if ( ! $order_id ) {
			return false;
		}

		if ( ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE )
			|| wp_is_post_autosave( $order_id )
			|| wp_is_post_revision( $order_id ) ) {
			return false;
		}

		if ( current_user_can( 'edit_shop_order', $order_id ) ) {
			return true;
		}

		// WooCommerce < 10.7 lacks HposOrderCapabilityHelper: with HPOS sync off,
		// map_meta_cap() checks placeholder/missing posts against generic blog caps.
		if ( ! class_exists( '\Automattic\WooCommerce\Internal\DataStores\Orders\HposOrderCapabilityHelper' )
			&& class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' )
			&& method_exists( '\Automattic\WooCommerce\Utilities\OrderUtil', 'custom_orders_table_usage_is_enabled' )
			&& \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled() ) {
			$post = function_exists( 'get_post' ) ? get_post( $order_id ) : null;
			if ( ! $post || 'shop_order_placehold' === $post->post_type ) {
				$order_type_ob = function_exists( 'get_post_type_object' ) ? get_post_type_object( 'shop_order' ) : null;
				if ( $order_type_ob && isset( $order_type_ob->cap->edit_others_posts, $order_type_ob->cap->edit_published_posts ) ) {
					return current_user_can( $order_type_ob->cap->edit_others_posts )
						&& current_user_can( $order_type_ob->cap->edit_published_posts );
				}
				return current_user_can( 'edit_others_shop_orders' )
					&& current_user_can( 'edit_published_shop_orders' );
			}
		}

		return false;
	}

	/**
	 * Checks if user has permissions to save data.
	 * AND Checks if not an autosave.
	 * AND Checks if not a revision.
	 *
	 * @return bool Can we create a payment by link now?
	 */
	private static function can_create_payment() {
		return self::can_edit_order( self::$order );
	}

	/**
	 * Flashes every error from self::$errors to WC_EBANX_Flash
	 *
	 * @return void
	 */
	private static function send_errors() {
		WC_EBANX_Flash::clear_messages();
		foreach ( array_unique( self::$errors ) as $error ) {
			WC_EBANX_Flash::add_message( $error );
		}
	}


	/**
	 *
	 * @return object
	 */
	private static function send_request() {
		$person = new Person(
			[
				'name'  => self::$order->get_billing_first_name() . ' ' . self::$order->get_billing_last_name(),
				'email' => self::$order->get_billing_email(),
			]
		);

		$address = new Address( [ 'country' => Country::fromIso( self::$order->get_billing_country() ) ] );

		$data = new Request(
			[
				'person'              => $person,
				'address'             => $address,
				'orderNumber'         => self::$order->get_id(),
				'type'                => empty( self::$order->get_payment_method() ) ? '_all' : WC_EBANX_Constants::$gateway_to_payment_type_code[ self::$order->get_payment_method() ],
				'merchantPaymentCode' => substr( self::$order->get_id() . '_' . md5( time() ), 0, 40 ),
				'amount'              => self::$order->get_total(),
				'maxInstalments'      => WC_EBANX_Helper::get_order_meta( self::$order, '_ebanx_instalments', true ),
				'manualReview'        => 'yes' === self::$configs->settings['manual_review_enabled'],
			]
		);

		$response = false;
		try {
			$response = ( new WC_EBANX_Api( self::$configs, self::$order->get_order_currency() ) )->ebanx()->hosted()->create( $data );
		} catch ( Exception $e ) {
			self::add_error( $e->getMessage() );
			self::send_errors();
		} finally {
			WC_EBANX_Payment_By_Link_Logger::persist(
				[
					'request'  => $data,
					'response' => $response,
					'errors'   => self::$errors,
				]
			);
		}

		return $response;
	}

	/**
	 * If the request was successful, this method is called before ending the proccess
	 *
	 * @param  string $hash The payment hash.
	 * @param  string $url  The payment url.
	 * @return void
	 */
	private static function post_request( $hash, $url ) {
		self::$order->add_order_note( __( 'EBANX: Your order was created via EBANX.', 'woocommerce-gateway-ebanx' ) );
		self::$order->update_meta_data( '_ebanx_payment_hash', $hash );
		self::$order->update_meta_data( '_ebanx_checkout_url', $url );
		self::$order->save();
	}

	/**
	 * Check if the error is not already in the array and add it.
	 * To make sure it will show no duplicates.
	 *
	 * @param string $error The error message.
	 */
	private static function add_error( $error ) {
		if ( ! in_array( $error, self::$errors ) ) {
			self::$errors[] = $error;
		}
	}

	/**
	 *
	 * @param object $request
	 *
	 * @return string
	 */
	private static function get_error_message( $request ) {
		if ( WP_DEBUG ) {
			return $request->status_code . ': ' . $request->status_message;
		}

		switch ( $request->status_code ) {
			case 'BP-R-32':
				// Amount must be less than {currency_code} {amount}.
				$value         = explode( ' ', substr( $request->status_message, 25 ) );
				$currency_code = $value[0];
				$amount        = number_format( $value[1], 0, wc_get_price_decimal_separator(), wc_get_price_thousand_separator() );

				return sprintf( __( "Your transaction's value must be lower than %1\$s %2\$s. Please, set a lower one.", 'woocommerce-gateway-ebanx' ), $currency_code, $amount );
			default:
				return __( 'We couldn\'t create your EBANX order. Could you review your fields and try again?', 'woocommerce-gateway-ebanx' );
		}
	}
}
