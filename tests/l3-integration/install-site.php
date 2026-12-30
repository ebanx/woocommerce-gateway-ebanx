<?php
/**
 * Installs WordPress, activates WooCommerce + EBANX plugin, configures Classic
 * or HPOS (sync OFF) storage, and seeds deterministic test users & settings.
 *
 * Designed to run cleanly across PHP 7.3–8.5, WP 5.5–7.2, and WC 4.5–11.4
 * without requiring WP-CLI.
 */

if ( 'cli' !== PHP_SAPI ) {
	fwrite( STDERR, "install-site.php must be run via CLI\n" );
	exit( 1 );
}

error_reporting( E_ALL );
ini_set( 'display_errors', 'stderr' );

$wp_path      = isset( $argv[1] ) ? rtrim( $argv[1], '/' ) : '';
$storage_mode = isset( $argv[2] ) ? strtolower( $argv[2] ) : 'hpos';
$site_url     = isset( $argv[3] ) ? rtrim( $argv[3], '/' ) : 'http://127.0.0.1:18080';

if ( '' === $wp_path || ! file_exists( $wp_path . '/wp-config.php' ) ) {
	fwrite( STDERR, "Usage: php install-site.php <wp_path> <classic|hpos> <site_url>\n" );
	exit( 1 );
}

$_SERVER['HTTP_HOST']       = parse_url( $site_url, PHP_URL_HOST ) . ':' . ( parse_url( $site_url, PHP_URL_PORT ) ? parse_url( $site_url, PHP_URL_PORT ) : 80 );
$_SERVER['SERVER_NAME']     = parse_url( $site_url, PHP_URL_HOST );
$_SERVER['REQUEST_URI']     = '/';
$_SERVER['REQUEST_METHOD']  = 'GET';
$_SERVER['SERVER_PROTOCOL'] = 'HTTP/1.1';

define( 'WP_INSTALLING', true );
require_once $wp_path . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/upgrade.php';
require_once ABSPATH . 'wp-admin/includes/plugin.php';
require_once ABSPATH . 'wp-admin/includes/user.php';

if ( ! is_blog_installed() ) {
	$result = wp_install(
		'EBANX L3 Test Store',
		'admin',
		'admin@ebanx-l3.local',
		false,
		'',
		'ebanx-l3-admin-pass'
	);
	if ( is_wp_error( $result ) ) {
		fwrite( STDERR, 'wp_install failed: ' . $result->get_error_message() . "\n" );
		exit( 1 );
	}
}

update_option( 'siteurl', $site_url );
update_option( 'home', $site_url );
update_option( 'permalink_structure', '' );

// Create deterministic test users (shop_manager + customer/subscriber).
$ensure_user = function ( $login, $email, $pass, $role ) {
	$user = get_user_by( 'login', $login );
	if ( ! $user ) {
		$uid = wp_create_user( $login, $pass, $email );
		if ( is_wp_error( $uid ) ) {
			fwrite( STDERR, "Failed to create user {$login}: " . $uid->get_error_message() . "\n" );
			exit( 1 );
		}
		$user = new WP_User( $uid );
	}
	$user->set_role( $role );
	return $user->ID;
};

// Activate WooCommerce first so its roles (shop_manager, customer) exist.
$wc_plugin = 'woocommerce/woocommerce.php';
if ( ! is_plugin_active( $wc_plugin ) ) {
	$activated = activate_plugin( $wc_plugin, '', false, true );
	if ( is_wp_error( $activated ) ) {
		fwrite( STDERR, 'Failed to activate WooCommerce: ' . $activated->get_error_message() . "\n" );
		exit( 1 );
	}
}

// Ensure WooCommerce core tables and roles are installed.
if ( ! class_exists( 'WC_Install' ) && file_exists( WP_PLUGIN_DIR . '/woocommerce/includes/class-wc-install.php' ) ) {
	require_once WP_PLUGIN_DIR . '/woocommerce/includes/class-wc-install.php';
}
if ( class_exists( 'WC_Install' ) ) {
	WC_Install::install();
	if ( method_exists( 'WC_Install', 'create_roles' ) ) {
		WC_Install::create_roles();
	}
}

$ensure_user( 'manager', 'manager@ebanx-l3.local', 'ebanx-l3-manager-pass', 'shop_manager' );
$ensure_user( 'customer', 'customer@ebanx-l3.local', 'ebanx-l3-customer-pass', 'customer' );
$ensure_user( 'subscriber', 'subscriber@ebanx-l3.local', 'ebanx-l3-sub-pass', 'subscriber' );

// Configure WooCommerce currency, store visibility, & storage mode.
update_option( 'woocommerce_currency', 'BRL' );
update_option( 'woocommerce_default_country', 'BR:PR' );
update_option( 'woocommerce_coming_soon', 'no' );
update_option( 'woocommerce_store_pages_only', 'no' );
update_option( 'woocommerce_show_marketplace_suggestions', 'no' );
update_option( 'woocommerce_allow_tracking', 'no' );
// Prevent WooCommerce core admin inbox-notification pollers (e.g. WC 5.7) from phoning woocommerce.com during L3 runs.
set_transient( 'wc_remote_inbox_notifications_specs', array(), DAY_IN_SECONDS );
set_transient( 'woocommerce_admin_remote_inbox_notifications_specs', array(), DAY_IN_SECONDS );
set_transient( 'woocommerce_admin_payment_gateway_suggestions_specs', array(), DAY_IN_SECONDS );

if ( 'hpos' === $storage_mode ) {
	update_option( 'woocommerce_custom_orders_table_enabled', 'yes' );
	update_option( 'woocommerce_custom_orders_table_data_sync_enabled', 'no' );
	update_option( 'woocommerce_feature_custom_order_tables_enabled', 'yes' );

	// Create HPOS custom order tables if the DataSynchronizer is present.
	if ( function_exists( 'wc_get_container' ) && class_exists( '\Automattic\WooCommerce\Internal\DataStores\Orders\DataSynchronizer' ) ) {
		try {
			$sync = wc_get_container()->get( \Automattic\WooCommerce\Internal\DataStores\Orders\DataSynchronizer::class );
			if ( method_exists( $sync, 'create_database_tables' ) ) {
				$sync->create_database_tables();
			}
		} catch ( \Throwable $e ) {
			fwrite( STDERR, 'Warning creating HPOS tables via container: ' . $e->getMessage() . "\n" );
		}
	}
} else {
	update_option( 'woocommerce_custom_orders_table_enabled', 'no' );
	update_option( 'woocommerce_custom_orders_table_data_sync_enabled', 'no' );
	update_option( 'woocommerce_feature_custom_order_tables_enabled', 'no' );
}

// Activate EBANX plugin and ensure custom tables (e.g. wp_ebanx_logs) exist.
$ebanx_plugin = 'woocommerce-gateway-ebanx/woocommerce-gateway-ebanx.php';
if ( ! is_plugin_active( $ebanx_plugin ) ) {
	$activated = activate_plugin( $ebanx_plugin, '', false, true );
	if ( is_wp_error( $activated ) ) {
		fwrite( STDERR, 'Failed to activate EBANX plugin: ' . $activated->get_error_message() . "\n" );
		exit( 1 );
	}
}
if ( class_exists( 'WC_EBANX_Database' ) ) {
	WC_EBANX_Database::migrate();
}

// Seed deterministic sandbox global settings (zero real credentials).
update_option(
	'woocommerce_ebanx-global_settings',
	array(
		'sandbox_mode_enabled'               => 'yes',
		'sandbox_private_key'                => 'l3_stub_sandbox_private_key',
		'sandbox_public_key'                 => 'l3_stub_sandbox_public_key',
		'live_private_key'                   => '',
		'live_public_key'                    => '',
		'brazil_payment_methods'             => array( 'ebanx-credit-card-br', 'ebanx-banking-ticket', 'ebanx-tef', 'ebanx-pix', 'ebanx-banktransfer', 'ebanx-wallet-mercadopago', 'ebanx-wallet-picpay', 'ebanx-wallet-paypal' ),
		'mexico_payment_methods'             => array( 'ebanx-credit-card-mx', 'ebanx-debit-card', 'ebanx-oxxo', 'ebanx-spei', 'ebanx-wallet-mercadopago' ),
		'colombia_payment_methods'           => array( 'ebanx-credit-card-co', 'ebanx-baloto', 'ebanx-eft', 'ebanx-wallet-nequi' ),
		'peru_payment_methods'               => array( 'ebanx-pagoefectivo', 'ebanx-safetypay' ),
		'chile_payment_methods'              => array( 'ebanx-sencillito', 'ebanx-servipag', 'ebanx-webpay', 'ebanx-multicaja', 'ebanx-wallet-machpay' ),
		'argentina_payment_methods'          => array( 'ebanx-credit-card-ar', 'ebanx-efectivo' ),
		'bolivia_payment_methods'            => array( 'ebanx-pagosnet' ),
		'ecuador_payment_methods'            => array( 'ebanx-safetypay' ),
		'save_card_data'                     => 'yes',
		'one_click'                          => 'yes',
		'capture_enabled'                    => 'yes',
		'manual_review_enabled'              => 'no',
		'require_documents'                  => 'no',
		'show_local_amount'                  => 'yes',
		'debug_enabled'                      => 'yes',
		'brazil_taxes_options'               => array( 'cpf', 'cnpj' ),
		'credit_card_instalments'            => '12',
		'br_credit_card_instalments'         => '12',
		'mx_credit_card_instalments'         => '12',
		'co_credit_card_instalments'         => '12',
		'ar_credit_card_instalments'         => '12',
		'due_date_days'                      => '3',
	)
);

global $wp_version;
$wc_version = defined( 'WC_VERSION' ) ? WC_VERSION : 'unknown';
echo sprintf(
	"L3 site provisioned: PHP=%s WP=%s WC=%s storage=%s url=%s\n",
	PHP_VERSION,
	$wp_version,
	$wc_version,
	$storage_mode,
	$site_url
);
