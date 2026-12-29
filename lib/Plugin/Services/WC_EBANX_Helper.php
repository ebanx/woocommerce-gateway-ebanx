<?php

namespace EBANX\Plugin\Services;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! defined( 'IS_TEST' ) ) {
	require_once WC_EBANX_GATEWAYS_DIR . 'class-wc-ebanx-global-gateway.php';
}

use RuntimeException as RuntimeException;
use Ebanx\Benjamin\Services\Gateways\CreditCard;
use Ebanx\Benjamin\Models\Configs\Config;
use Ebanx\Benjamin\Models\Configs\CreditCardConfig;

abstract class WC_EBANX_Helper {

	/**
	 * Flatten an array
	 *
	 * @param  array $array The array to flatten.
	 * @return array        The new array flatted
	 */
	public static function flatten( array $array ) {
		$return = array();
		array_walk_recursive(
			$array, function( $value ) use ( &$return ) {
			$return[] = $value;
		}
		);

		return $return;
	}

	/**
	 * Return config integration key by environment.
	 *
	 * @return string
	 */
	public static function get_integration_key() {
		$config = new \WC_EBANX_Global_Gateway();

		return 'yes' === $config->settings['sandbox_mode_enabled'] ? $config->settings['sandbox_private_key'] : $config->settings['live_private_key'];
	}

	/**
	 * Splits address in street name, house number and addition
	 *
	 * @param  string $address  Address to be split.
	 * @throws RuntimeException When it is impossible to split the address by regex matching.
	 *
	 * @return array
	 */
	public static function split_street( $address ) {
		$result = preg_match( '/^([^,\-\/\#0-9]*)\s*[,\-\/\#]?\s*([0-9]+)\s*[,\-\/]?\s*([^,\-\/]*)(\s*[,\-\/]?\s*)([^,\-\/]*)$/', $address, $matches );

		if ( false === $result ) {
			throw new RuntimeException( sprintf( 'Problems trying to parse address: \'%s\'', $address ) );
		}

		if ( 0 === $result ) {
			return array(
				'streetName'        => $address,
				'houseNumber'       => '',
				'additionToAddress' => '',
			);
		}

		$street_name         = $matches[1];
		$house_number        = $matches[2];
		$addition_to_address = $matches[3] . $matches[4] . $matches[5];

		if ( empty( $street_name ) ) {
			$street_name         = $matches[3];
			$addition_to_address = $matches[5];
		}

		return array(
			'streetName'        => $street_name,
			'houseNumber'       => $house_number,
			'additionToAddress' => $addition_to_address,
		);
	}

	/**
	 * Get post id from meta key and value
	 *
	 * @param string     $key
	 * @param mixed      $value
	 * @param array|null $post_types Optional list of post types to restrict lookup.
	 * @return int|bool
	 */
	public static function get_post_id_by_meta_key_and_value( $key, $value, $post_types = null ) {
		if ( ! function_exists( 'get_posts' ) ) {
			return false;
		}

		if ( ! is_array( $post_types ) || empty( $post_types ) ) {
			$post_types = function_exists( 'get_post_types' )
				? array_values( get_post_types( array(), 'names' ) )
				: array( 'shop_order', 'shop_order_placehold' );
		}

		$post_statuses = function_exists( 'get_post_stati' )
			? array_values( array_unique( array_merge( array_keys( get_post_stati() ), array( 'trash' ) ) ) )
			: array( 'any', 'trash' );

		$posts = get_posts(
			array(
				'post_type'              => $post_types,
				'post_status'            => $post_statuses,
				'posts_per_page'         => 1,
				'fields'                 => 'ids',
				'no_found_rows'          => true,
				'suppress_filters'       => true,
				'update_post_term_cache' => false,
				'update_post_meta_cache' => false,
				'meta_query'             => array(
					array(
						'key'     => (string) $key,
						'value'   => (string) $value,
						'compare' => '=',
					),
				),
			)
		);

		return is_array( $posts ) && ! empty( $posts ) ? absint( $posts[0] ) : false;
	}

	/**
	 * Read order metadata using WooCommerce Order CRUD with legacy postmeta fallback.
	 *
	 * @param \WC_Order|int $order
	 * @param string        $key
	 * @param bool          $single
	 * @return mixed
	 */
	public static function get_order_meta( $order, $key, $single = true ) {
		if ( is_numeric( $order ) && function_exists( 'wc_get_order' ) ) {
			$order = wc_get_order( absint( $order ) );
		}

		if ( $order instanceof \WC_Order ) {
			if ( method_exists( $order, 'meta_exists' ) && $order->meta_exists( $key ) ) {
				return $order->get_meta( $key, $single );
			}

			$value = $order->get_meta( $key, $single );
			if ( $single ) {
				if ( '' !== $value && null !== $value ) {
					return $value;
				}
			} elseif ( is_array( $value ) && ! empty( $value ) ) {
				return $value;
			}

			if ( function_exists( 'get_post_meta' ) ) {
				$post_type = function_exists( 'get_post_type' ) ? get_post_type( $order->get_id() ) : 'shop_order';
				if ( in_array( $post_type, array( 'shop_order', 'shop_order_placehold' ), true ) ) {
					return get_post_meta( $order->get_id(), $key, $single );
				}
			}

			return $value;
		}

		return $single ? '' : array();
	}

	/**
	 * Find an order ID by meta key and value (HPOS-compatible with legacy postmeta fallback).
	 *
	 * @param string $key
	 * @param mixed  $value
	 * @return int|bool
	 */
	public static function get_order_id_by_meta_key_and_value( $key, $value ) {
		if ( function_exists( 'wc_get_orders' ) ) {
			$orders = wc_get_orders(
				array(
					'limit'      => 1,
					'return'     => 'ids',
					'meta_query' => array(
						array(
							'key'     => $key,
							'value'   => $value,
							'compare' => '=',
						),
					),
				)
			);
			if ( is_array( $orders ) && ! empty( $orders ) ) {
				$order_id = absint( $orders[0] );
				if ( $order_id > 0 ) {
					$order = function_exists( 'wc_get_order' ) ? wc_get_order( $order_id ) : null;
					if ( $order instanceof \WC_Order && (string) self::get_order_meta( $order, $key, true ) === (string) $value ) {
						return $order_id;
					}
				}
			}
		}

		$legacy_id = self::get_post_id_by_meta_key_and_value(
			$key,
			$value,
			array( 'shop_order', 'shop_order_placehold' )
		);
		if ( $legacy_id ) {
			$order_id = absint( $legacy_id );
			if ( $order_id > 0 && function_exists( 'wc_get_order' ) ) {
				$order = wc_get_order( $order_id );
				if ( $order instanceof \WC_Order && (string) self::get_order_meta( $order, $key, true ) === (string) $value ) {
					return $order_id;
				}
			}
		}

		return false;
	}

	/**
	 *
	 * @param array $array
	 *
	 * @return object
	 */
	public static function array_to_object( $array ) {
		foreach ( $array as $key => $value ) {
			if ( is_array( $value ) ) {
				$array[ $key ] = static::array_to_object( $value );
			}
		}
		return (object) $array;
	}

	/**
	 *
	 * Verifies if user cart has any subscription product
	 *
	 * @return bool
	 */
	public static function checkout_contains_subscription() {
		if ( class_exists( 'WC_Subscription' ) ) {
			return \WC_Subscriptions_Cart::cart_contains_subscription() || self::product_contains_subscription();
		}

		return false;
	}

	/**
	 *
	 *
	 * @return boolean
	 */
	private static function product_contains_subscription() {
		global $product;
		if ( is_null( $product ) ) {
			return false;
		}
		return strpos( get_class( $product ), 'Subscription' ) !== false;
	}

	/**
	 *
	 * @param string $country_abbr
	 *
	 * @return mixed
	 */
	public static function get_instalments_by_country( $country_abbr ) {
		$config             = new Config();
		$credit_card_config = new CreditCardConfig();
		$credit_card        = new CreditCard( $config, $credit_card_config );
		return $credit_card->getInstalmentsByCountry( WC_EBANX_Constants::COUNTRY_NAME_FROM_ABBREVIATION[ $country_abbr ] );
	}

	/**
	 *
	 * Verifies if IOF like taxes should be applied.
	 *
	 * @return bool
	 */
	public static function should_apply_taxes() {
		$configs = new \WC_EBANX_Global_Gateway();

		return $configs->get_setting_or_default( 'add_iof_to_local_amount_enabled', 'yes' ) === 'yes';
	}

	/**
	 * @param WC_EBANX_Global_Gateway $configs
	 *
	 * @return array
	 */
	public static function plugin_check( \WC_EBANX_Global_Gateway $configs ) {
		global $wpdb;

		$all_plugins   = get_plugins();
		$list          = [];
		$list['php']   = phpversion();
		$list['mysql'] = $wpdb->db_version();

		$list['plugins'] = [];
		foreach ( $all_plugins as $plugin ) {
			$list['plugins'][ $plugin['Name'] ] = $plugin['Version'];
		}

		$list['configs']                             = [];
		$list['configs']['save_card_data']           = self::get_config_value( 'save_card_data', $configs->settings );
		$list['configs']['one_click']                = self::get_config_value( 'one_click', $configs->settings );
		$list['configs']['capture_enabled']          = self::get_config_value( 'capture_enabled', $configs->settings );
		$list['configs']['manual_review_enabled']    = self::get_config_value( 'manual_review_enabled', $configs->settings );
		$list['configs']['due_date_days']            = self::get_config_value( 'due_date_days', $configs->settings );
		$list['configs']['checkout_manager_enabled'] = self::get_config_value( 'checkout_manager_enabled', $configs->settings );
		$list['configs']['show_local_amount']        = self::get_config_value( 'show_local_amount', $configs->settings );
		$list['configs']['show_exchange_rate']       = self::get_config_value( 'show_exchange_rate', $configs->settings );
		$list['configs']['add_iof']                  = self::get_config_value( 'add_iof_to_local_amount_enabled', $configs->settings );
		$list['configs']['checkout_custom_phone']    = self::get_config_value('checkout_custom_phone', $configs->settings );

		$list = self::create_country_config( 'ar', $configs, $list );
		$list = self::create_country_config( 'br', $configs, $list );
		$list = self::create_country_config( 'co', $configs, $list );
		$list = self::create_country_config( 'mx', $configs, $list );

		return $list;
	}

	/**
	 * Create list by country
	 *
	 * @param string $country
	 * @param object $configs
	 * @param array  $list
	 *
	 * @return array
	 */
	private static function create_country_config( $country, $configs, $list ) {
		$list['configs'][ $country ]['interest_rates_enabled']   = self::get_config_value( "{$country}_interest_rates_enabled", $configs->settings );
		$list['configs'][ $country ]['credit_card_instalments']  = self::get_config_value( "{$country}_credit_card_instalments", $configs->settings );
		$list['configs'][ $country ]['min_instalment_value_brl'] = self::get_config_value( "{$country}_br_min_instalment_value_brl", $configs->settings );
		return $list;
	}

	/**
	 * @param string $index
	 * @param array  $config
	 *
	 * @return string
	 */
	private static function get_config_value( $index, $config ) {
		return array_key_exists( $index, $config ) ? $config[ $index ] : '';
	}

	/**
	 * Performs a safe redirect allowing only WordPress-configured local hosts
	 * (home_url, site_url, admin_url) so split-origin storefronts still reach
	 * local admin/account pages without broadly allowlisting external hosts.
	 *
	 * @param string $location
	 * @param int    $status
	 *
	 * @return bool
	 */
	public static function safe_redirect( $location, $status = 302 ) {
		$local_hosts = array();
		$local_urls  = array();

		if ( function_exists( 'home_url' ) ) {
			$local_urls[] = home_url();
		}
		if ( function_exists( 'site_url' ) ) {
			$local_urls[] = site_url();
		}
		if ( function_exists( 'admin_url' ) ) {
			$local_urls[] = admin_url();
		}

		foreach ( $local_urls as $url ) {
			$host = function_exists( 'wp_parse_url' ) ? wp_parse_url( $url, PHP_URL_HOST ) : parse_url( $url, PHP_URL_HOST );
			if ( is_string( $host ) && '' !== $host ) {
				$local_hosts[] = $host;
			}
		}

		$local_hosts = array_values( array_unique( $local_hosts ) );
		$filter      = function ( $hosts ) use ( $local_hosts ) {
			return array_values( array_unique( array_merge( (array) $hosts, $local_hosts ) ) );
		};

		if ( function_exists( 'add_filter' ) ) {
			add_filter( 'allowed_redirect_hosts', $filter );
		}

		try {
			return wp_safe_redirect( $location, $status );
		} finally {
			if ( function_exists( 'remove_filter' ) ) {
				remove_filter( 'allowed_redirect_hosts', $filter );
			}
		}
	}
}
