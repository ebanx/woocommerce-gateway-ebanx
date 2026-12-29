<?php
/**
 * Minimal deterministic WordPress/WooCommerce stubs for L2 PHP unit tests.
 * Compatible with PHP 7.3 through PHP 8.5 under E_ALL.
 */

define( 'ABSPATH', __DIR__ . '/stubs/' );
define( 'IS_TEST', true );
define( 'WC_EBANX_TEMPLATES_DIR', __DIR__ . '/stubs/templates/' );

if ( ! defined( 'DB_HOST' ) ) {
	define( 'DB_HOST', '127.0.0.1' );
}
if ( ! defined( 'DB_USER' ) ) {
	define( 'DB_USER', 'invalid_l2_user' );
}
if ( ! defined( 'DB_PASSWORD' ) ) {
	define( 'DB_PASSWORD', 'invalid_l2_pass' );
}

$repo_root = realpath( __DIR__ . '/../..' );
if ( file_exists( $repo_root . '/vendor/autoload.php' ) ) {
	require_once $repo_root . '/vendor/autoload.php';
}

spl_autoload_register(
	function ( $class ) use ( $repo_root ) {
		$prefix = 'EBANX\\Plugin\\';
		if ( 0 !== strpos( $class, $prefix ) ) {
			return;
		}
		$relative = substr( $class, strlen( $prefix ) );
		$file     = $repo_root . '/lib/Plugin/' . str_replace( '\\', '/', $relative ) . '.php';
		if ( file_exists( $file ) ) {
			require_once $file;
		}
	}
);

require_once $repo_root . '/database/class-wc-ebanx-database.php';

/**
 * Shared mutable test state for WordPress/WooCommerce function stubs.
 */
class EBANX_L2_WP_State {
	public static $orders = array();
	public static $post_meta = array();
	public static $post_types = array();
	public static $wc_get_orders_results = array();
	public static $get_posts_results = array();
	public static $get_posts_calls = array();
	public static $wc_get_orders_calls = array();
	public static $actions = array();

	public static function reset() {
		self::$orders                = array();
		self::$post_meta             = array();
		self::$post_types            = array();
		self::$wc_get_orders_results = array();
		self::$get_posts_results     = array();
		self::$get_posts_calls       = array();
		self::$wc_get_orders_calls   = array();
		self::$actions               = array();
	}
}

if ( ! class_exists( 'WC_Order' ) ) {
	class WC_Order {
		private $id;
		private $meta;

		public function __construct( $id, array $meta = array() ) {
			$this->id   = (int) $id;
			$this->meta = $meta;
		}

		public function get_id() {
			return $this->id;
		}

		public function meta_exists( $key ) {
			return array_key_exists( $key, $this->meta );
		}

		public function get_meta( $key, $single = true ) {
			if ( ! array_key_exists( $key, $this->meta ) ) {
				return $single ? '' : array();
			}
			return $this->meta[ $key ];
		}
	}
}

class EBANX_L2_Mock_WPDB {
	public $prefix = 'wp_';
	public $calls = array();
	public $next_results = array();
	public $next_insert = 1;
	public $next_delete = 1;
	public $next_query = 1;

	public function prepare( $query, $args = null ) {
		$this->calls[] = array(
			'method' => 'prepare',
			'query'  => $query,
			'args'   => $args,
		);
		$values = is_array( $args ) ? $args : array_slice( func_get_args(), 1 );
		$idx    = 0;
		return preg_replace_callback(
			'/%s/',
			function () use ( $values, &$idx ) {
				$val = isset( $values[ $idx ] ) ? (string) $values[ $idx ] : '';
				$idx++;
				return "'" . addslashes( $val ) . "'";
			},
			$query
		);
	}

	public function get_results( $sql ) {
		$this->calls[] = array(
			'method' => 'get_results',
			'sql'    => $sql,
		);
		return $this->next_results;
	}

	public function insert( $table, $data ) {
		$this->calls[] = array(
			'method' => 'insert',
			'table'  => $table,
			'data'   => $data,
		);
		return $this->next_insert;
	}

	public function delete( $table, $where, $format = null ) {
		$this->calls[] = array(
			'method' => 'delete',
			'table'  => $table,
			'where'  => $where,
			'format' => $format,
		);
		return $this->next_delete;
	}

	public function query( $sql ) {
		$this->calls[] = array(
			'method' => 'query',
			'sql'    => $sql,
		);
		return $this->next_query;
	}
}

if ( ! function_exists( 'absint' ) ) {
	function absint( $maybeint ) {
		return abs( (int) $maybeint );
	}
}

if ( ! function_exists( 'wc_get_order' ) ) {
	function wc_get_order( $id ) {
		$id = absint( $id );
		return isset( EBANX_L2_WP_State::$orders[ $id ] ) ? EBANX_L2_WP_State::$orders[ $id ] : false;
	}
}

if ( ! function_exists( 'wc_get_orders' ) ) {
	function wc_get_orders( $args ) {
		EBANX_L2_WP_State::$wc_get_orders_calls[] = $args;
		return EBANX_L2_WP_State::$wc_get_orders_results;
	}
}

if ( ! function_exists( 'get_posts' ) ) {
	function get_posts( $args ) {
		EBANX_L2_WP_State::$get_posts_calls[] = $args;
		return EBANX_L2_WP_State::$get_posts_results;
	}
}

if ( ! function_exists( 'get_post_meta' ) ) {
	function get_post_meta( $post_id, $key, $single = false ) {
		$post_id = absint( $post_id );
		if ( isset( EBANX_L2_WP_State::$post_meta[ $post_id ] ) && array_key_exists( $key, EBANX_L2_WP_State::$post_meta[ $post_id ] ) ) {
			return EBANX_L2_WP_State::$post_meta[ $post_id ][ $key ];
		}
		return $single ? '' : array();
	}
}

if ( ! function_exists( 'get_post_type' ) ) {
	function get_post_type( $post_id ) {
		$post_id = absint( $post_id );
		return isset( EBANX_L2_WP_State::$post_types[ $post_id ] ) ? EBANX_L2_WP_State::$post_types[ $post_id ] : false;
	}
}

if ( ! function_exists( 'get_post_stati' ) ) {
	function get_post_stati() {
		return array(
			'wc-pending'    => 'wc-pending',
			'wc-processing' => 'wc-processing',
			'wc-completed'  => 'wc-completed',
		);
	}
}

if ( ! function_exists( 'add_action' ) ) {
	function add_action( $tag, $callback ) {
		EBANX_L2_WP_State::$actions[ $tag ][] = $callback;
	}
}

if ( ! function_exists( 'esc_attr' ) ) {
	function esc_attr( $text ) {
		return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
	}
}

if ( ! function_exists( 'wp_kses_post' ) ) {
	function wp_kses_post( $data ) {
		$clean = preg_replace( '#<script\b[^>]*>.*?</script>#is', '', (string) $data );
		return strip_tags( $clean, '<a><b><strong><i><em><p><br><code><span>' );
	}
}

if ( ! function_exists( 'sanitize_file_name' ) ) {
	function sanitize_file_name( $filename ) {
		$filename = preg_replace( '/[^a-zA-Z0-9._-]/', '', (string) $filename );
		$filename = str_replace( '..', '', $filename );
		return trim( $filename, '.-' );
	}
}

if ( ! function_exists( 'wp_unslash' ) ) {
	function wp_unslash( $value ) {
		return is_string( $value ) ? stripslashes( $value ) : $value;
	}
}

if ( ! function_exists( 'sanitize_text_field' ) ) {
	function sanitize_text_field( $str ) {
		return trim( strip_tags( (string) $str ) );
	}
}

class EBANX_L2_Assertion_Failed extends RuntimeException {}

class EBANX_L2_Skipped extends RuntimeException {}

abstract class EBANX_L2_TestCase {
	public $assertions = 0;

	public function setUp() {}

	protected function markTestSkipped( $reason ) {
		throw new EBANX_L2_Skipped( (string) $reason );
	}

	protected function assertSame( $expected, $actual, $message = '' ) {
		$this->assertions++;
		if ( $expected !== $actual ) {
			throw new EBANX_L2_Assertion_Failed(
				sprintf(
					'%sExpected %s, got %s',
					$message ? $message . ': ' : '',
					var_export( $expected, true ),
					var_export( $actual, true )
				)
			);
		}
	}

	protected function assertTrue( $condition, $message = '' ) {
		$this->assertSame( true, (bool) $condition, $message );
	}

	protected function assertFalse( $condition, $message = '' ) {
		$this->assertSame( false, (bool) $condition, $message );
	}

	protected function assertStringContains( $needle, $haystack, $message = '' ) {
		$this->assertions++;
		if ( false === strpos( (string) $haystack, (string) $needle ) ) {
			throw new EBANX_L2_Assertion_Failed(
				sprintf(
					'%sExpected string %s to contain %s',
					$message ? $message . ': ' : '',
					var_export( $haystack, true ),
					var_export( $needle, true )
				)
			);
		}
	}

	protected function assertStringNotContains( $needle, $haystack, $message = '' ) {
		$this->assertions++;
		if ( false !== strpos( (string) $haystack, (string) $needle ) ) {
			throw new EBANX_L2_Assertion_Failed(
				sprintf(
					'%sExpected string %s NOT to contain %s',
					$message ? $message . ': ' : '',
					var_export( $haystack, true ),
					var_export( $needle, true )
				)
			);
		}
	}

	protected function assertThrows( $exception_class, callable $fn, $message = '' ) {
		$this->assertions++;
		try {
			$fn();
		} catch ( \Throwable $e ) {
			if ( $e instanceof $exception_class ) {
				return;
			}
			throw new EBANX_L2_Assertion_Failed(
				sprintf(
					'%sExpected %s, caught %s: %s',
					$message ? $message . ': ' : '',
					$exception_class,
					get_class( $e ),
					$e->getMessage()
				)
			);
		}
		throw new EBANX_L2_Assertion_Failed(
			sprintf( '%sExpected %s to be thrown', $message ? $message . ': ' : '', $exception_class )
		);
	}
}
