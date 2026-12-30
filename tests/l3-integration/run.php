<?php
/**
 * Verification Stack L3 Integration & HTTP Test Runner.
 *
 * Boots the loopback EBANX stub server and local WordPress PHP HTTP server,
 * loads WordPress + WooCommerce + EBANX plugin under E_ALL, discovers and runs
 * tests/l3-integration/suites/*Test.php, and fails closed on:
 *   - zero discovered test files or zero executed test methods
 *   - zero assertions in a non-skipped test
 *   - any unexpected plugin warning/notice/deprecation (CLI or HTTP)
 *   - any wpdb::prepare doing_it_wrong notice
 *   - any unexpected external-network egress violation
 */

if ( 'cli' !== PHP_SAPI ) {
	fwrite( STDERR, "L3 runner must be executed via CLI\n" );
	exit( 1 );
}

error_reporting( E_ALL );
ini_set( 'display_errors', '1' );

$start_time = microtime( true );
$repo_root  = realpath( __DIR__ . '/../..' );
$wp_path    = getenv( 'EBANX_L3_WORKDIR' ) ? rtrim( getenv( 'EBANX_L3_WORKDIR' ), '/' ) : '/tmp/ebanx-l3-site';
$wp_port    = getenv( 'EBANX_L3_WP_PORT' ) ? (int) getenv( 'EBANX_L3_WP_PORT' ) : 18080;
$stub_port  = getenv( 'EBANX_L3_STUB_PORT' ) ? (int) getenv( 'EBANX_L3_STUB_PORT' ) : 18081;
$state_dir  = getenv( 'EBANX_L3_STUB_STATE_DIR' ) ? rtrim( getenv( 'EBANX_L3_STUB_STATE_DIR' ), '/' ) : $wp_path . '/stub-state';

if ( ! file_exists( $wp_path . '/wp-load.php' ) ) {
	fwrite( STDERR, "FAIL: Provisioned WordPress not found at {$wp_path}. Run tests/l3-integration/provision.sh first.\n" );
	exit( 1 );
}

if ( ! is_dir( $state_dir ) ) {
	mkdir( $state_dir, 0777, true );
}

// Clear per-run state files.
foreach ( array( 'requests.jsonl', 'egress-violations.jsonl', 'doing-it-wrong.jsonl', 'plugin-warnings.jsonl', 'scenario.json' ) as $f ) {
	if ( file_exists( $state_dir . '/' . $f ) ) {
		unlink( $state_dir . '/' . $f );
	}
}

// Start loopback stub server and local WordPress HTTP server.
$server_pids = array();
$start_bg    = function ( $cmd, $log_file ) use ( &$server_pids ) {
	$full = sprintf( '%s >%s 2>&1 & echo $!', $cmd, escapeshellarg( $log_file ) );
	$pid  = trim( (string) shell_exec( $full ) );
	if ( ctype_digit( $pid ) ) {
		$server_pids[] = (int) $pid;
	}
};

register_shutdown_function(
	function () use ( &$server_pids ) {
		foreach ( $server_pids as $pid ) {
			if ( function_exists( 'posix_kill' ) ) {
				@posix_kill( $pid, 15 );
			} else {
				@exec( 'kill ' . (int) $pid . ' 2>/dev/null' );
			}
		}
	}
);

$php_bin = defined( 'PHP_BINARY' ) && PHP_BINARY ? PHP_BINARY : 'php';
$start_bg(
	sprintf(
		'EBANX_L3_STUB_STATE_DIR=%s %s -S 127.0.0.1:%d %s',
		escapeshellarg( $state_dir ),
		escapeshellarg( $php_bin ),
		$stub_port,
		escapeshellarg( $repo_root . '/tests/l3-integration/stub-server.php' )
	),
	$state_dir . '/stub-server.log'
);

$start_bg(
	sprintf(
		'EBANX_L3_STUB_STATE_DIR=%s EBANX_L3_STUB_PORT=%d %s -S 127.0.0.1:%d -t %s',
		escapeshellarg( $state_dir ),
		$stub_port,
		escapeshellarg( $php_bin ),
		$wp_port,
		escapeshellarg( $wp_path )
	),
	$state_dir . '/wp-server.log'
);

$wait_http = function ( $url, $label ) {
	$deadline = microtime( true ) + 15.0;
	while ( microtime( true ) < $deadline ) {
		$ch = curl_init( $url );
		curl_setopt( $ch, CURLOPT_RETURNTRANSFER, true );
		curl_setopt( $ch, CURLOPT_TIMEOUT, 2 );
		curl_exec( $ch );
		$code = (int) curl_getinfo( $ch, CURLINFO_HTTP_CODE );
		if ( PHP_VERSION_ID < 80000 ) {
			curl_close( $ch );
		}
		if ( $code > 0 ) {
			return true;
		}
		usleep( 150000 );
	}
	fwrite( STDERR, "FAIL: Timed out waiting for {$label} at {$url}\n" );
	exit( 1 );
};

$wait_http( "http://127.0.0.1:{$stub_port}/__l3/health", 'L3 EBANX stub server' );
$wait_http( "http://127.0.0.1:{$wp_port}/wp-includes/version.php", 'L3 WordPress HTTP server' );

// CLI strict plugin-warning handler (captures any plugin warning/notice/deprecation).
$cli_plugin_warnings = array();
$plugin_root_prefix  = rtrim( $repo_root, '/' ) . '/';

set_error_handler(
	function ( $severity, $message, $file, $line ) use ( &$cli_plugin_warnings, $plugin_root_prefix ) {
		if ( 0 === ( error_reporting() & $severity ) ) {
			return false;
		}
		$real_file = realpath( (string) $file );
		if ( false === $real_file ) {
			$real_file = (string) $file;
		}
		if ( 0 === strpos( $real_file, $plugin_root_prefix )
			&& 0 !== strpos( $real_file, $plugin_root_prefix . 'vendor/' )
			&& 0 !== strpos( $real_file, $plugin_root_prefix . 'tests/' )
		) {
			$cli_plugin_warnings[] = array(
				'severity' => $severity,
				'message'  => $message,
				'file'     => substr( $real_file, strlen( $plugin_root_prefix ) ),
				'line'     => $line,
				'sapi'     => 'cli',
			);
		}
		return false;
	}
);

// Deliberately keep $_SERVER['SERVER_NAME'] unset during WP bootstrap to exercise CLI safety.
unset( $_SERVER['SERVER_NAME'] );
$_SERVER['HTTP_HOST']   = "127.0.0.1:{$wp_port}";
$_SERVER['REQUEST_URI'] = '/';

require_once $wp_path . '/wp-load.php';
// Restore full E_ALL after wp_debug_mode() so WP_DEBUG=false cannot suppress deprecations/notices.
error_reporting( E_ALL );

class EBANX_L3_Assertion_Failed extends RuntimeException {}
class EBANX_L3_Skipped extends RuntimeException {}

abstract class EBANX_L3_Test_Case {
	public $assertions = 0;

	protected $wp_url;
	protected $stub_url;
	protected $state_dir;
	protected $storage_mode;

	public function __construct( $wp_url, $stub_url, $state_dir, $storage_mode ) {
		$this->wp_url       = rtrim( $wp_url, '/' );
		$this->stub_url     = rtrim( $stub_url, '/' );
		$this->state_dir    = rtrim( $state_dir, '/' );
		$this->storage_mode = $storage_mode;
	}

	protected function setUp() {}
	protected function tearDown() {}

	public function runSetUp() {
		$this->setUp();
	}

	public function runTearDown() {
		$this->tearDown();
	}

	protected function markTestSkipped( $reason ) {
		throw new EBANX_L3_Skipped( (string) $reason );
	}

	protected function assertSame( $expected, $actual, $message = '' ) {
		$this->assertions++;
		if ( $expected !== $actual ) {
			throw new EBANX_L3_Assertion_Failed(
				( $message ? $message . ': ' : '' ) .
				'Expected ' . var_export( $expected, true ) . ', got ' . var_export( $actual, true )
			);
		}
	}

	protected function assertEquals( $expected, $actual, $message = '' ) {
		$this->assertions++;
		if ( $expected != $actual ) {
			throw new EBANX_L3_Assertion_Failed(
				( $message ? $message . ': ' : '' ) .
				'Expected ' . var_export( $expected, true ) . ', got ' . var_export( $actual, true )
			);
		}
	}

	protected function assertTrue( $value, $message = '' ) {
		$this->assertSame( true, $value, $message );
	}

	protected function assertFalse( $value, $message = '' ) {
		$this->assertSame( false, $value, $message );
	}

	protected function assertContains( $needle, $haystack, $message = '' ) {
		$this->assertions++;
		if ( is_string( $haystack ) ) {
			if ( false === strpos( $haystack, (string) $needle ) ) {
				throw new EBANX_L3_Assertion_Failed(
					( $message ? $message . ': ' : '' ) .
					"String does not contain " . var_export( $needle, true )
				);
			}
			return;
		}
		if ( is_array( $haystack ) ) {
			if ( ! in_array( $needle, $haystack, true ) ) {
				throw new EBANX_L3_Assertion_Failed(
					( $message ? $message . ': ' : '' ) .
					'Array does not contain ' . var_export( $needle, true )
				);
			}
			return;
		}
		throw new EBANX_L3_Assertion_Failed( 'assertContains expects string or array' );
	}

	protected function assertNotContains( $needle, $haystack, $message = '' ) {
		$this->assertions++;
		if ( is_string( $haystack ) && false !== strpos( $haystack, (string) $needle ) ) {
			throw new EBANX_L3_Assertion_Failed(
				( $message ? $message . ': ' : '' ) .
				'String unexpectedly contains ' . var_export( $needle, true )
			);
		}
	}

	protected function assertGreaterThan( $min, $actual, $message = '' ) {
		$this->assertions++;
		if ( ! ( $actual > $min ) ) {
			throw new EBANX_L3_Assertion_Failed(
				( $message ? $message . ': ' : '' ) .
				"Expected value > {$min}, got " . var_export( $actual, true )
			);
		}
	}

	protected function assertCount( $expected, $array, $message = '' ) {
		$this->assertSame( (int) $expected, count( $array ), $message );
	}

	protected function readJsonl( $filename ) {
		$path = $this->state_dir . '/' . $filename;
		if ( ! file_exists( $path ) ) {
			return array();
		}
		$lines = file( $path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES );
		$items = array();
		foreach ( $lines as $line ) {
			$decoded = json_decode( $line, true );
			if ( is_array( $decoded ) ) {
				$items[] = $decoded;
			}
		}
		return $items;
	}

	protected function resetStubLog() {
		$path = $this->state_dir . '/requests.jsonl';
		if ( file_exists( $path ) ) {
			unlink( $path );
		}
	}

	protected function getStubRequests() {
		return $this->readJsonl( 'requests.jsonl' );
	}

	protected function assertZeroStubRequests( $message = 'Expected zero outbound stub requests' ) {
		$this->assertCount( 0, $this->getStubRequests(), $message );
	}

	protected function setStubScenario( array $scenario ) {
		file_put_contents( $this->state_dir . '/scenario.json', json_encode( $scenario ) );
	}

	protected function clearStubScenario() {
		$path = $this->state_dir . '/scenario.json';
		if ( file_exists( $path ) ) {
			unlink( $path );
		}
	}

	protected function getEgressViolations() {
		return $this->readJsonl( 'egress-violations.jsonl' );
	}

	protected function clearEgressViolations() {
		$path = $this->state_dir . '/egress-violations.jsonl';
		if ( file_exists( $path ) ) {
			unlink( $path );
		}
	}

	protected function httpRequest( $method, $path, array $options = array() ) {
		$url     = ( 0 === strpos( $path, 'http://' ) || 0 === strpos( $path, 'https://' ) ) ? $path : $this->wp_url . $path;
		$ch      = curl_init( $url );
		$headers = array();

		curl_setopt( $ch, CURLOPT_CUSTOMREQUEST, strtoupper( $method ) );
		curl_setopt( $ch, CURLOPT_RETURNTRANSFER, true );
		curl_setopt( $ch, CURLOPT_TIMEOUT, 15 );
		curl_setopt( $ch, CURLOPT_FOLLOWLOCATION, ! empty( $options['follow_redirects'] ) );
		curl_setopt(
			$ch,
			CURLOPT_HEADERFUNCTION,
			function ( $curl, $header_line ) use ( &$headers ) {
				$len   = strlen( $header_line );
				$parts = explode( ':', $header_line, 2 );
				if ( 2 === count( $parts ) ) {
					$name             = strtolower( trim( $parts[0] ) );
					$headers[ $name ] = trim( $parts[1] );
				}
				return $len;
			}
		);

		$req_headers = isset( $options['headers'] ) && is_array( $options['headers'] ) ? $options['headers'] : array();
		if ( ! empty( $options['user_agent'] ) ) {
			curl_setopt( $ch, CURLOPT_USERAGENT, (string) $options['user_agent'] );
		}
		if ( ! empty( $options['cookie_jar'] ) ) {
			curl_setopt( $ch, CURLOPT_COOKIEJAR, (string) $options['cookie_jar'] );
			curl_setopt( $ch, CURLOPT_COOKIEFILE, (string) $options['cookie_jar'] );
		}
		if ( array_key_exists( 'body', $options ) ) {
			$body = is_array( $options['body'] ) ? http_build_query( $options['body'] ) : (string) $options['body'];
			curl_setopt( $ch, CURLOPT_POSTFIELDS, $body );
		}
		if ( ! empty( $req_headers ) ) {
			curl_setopt( $ch, CURLOPT_HTTPHEADER, $req_headers );
		}

		$body = (string) curl_exec( $ch );
		$code = (int) curl_getinfo( $ch, CURLINFO_HTTP_CODE );
		$err  = curl_error( $ch );
		if ( PHP_VERSION_ID < 80000 ) {
			curl_close( $ch );
		}

		return array(
			'status'  => $code,
			'headers' => $headers,
			'body'    => $body,
			'error'   => $err,
		);
	}
}

$suites_dir  = getenv( 'EBANX_L3_SUITES_DIR' ) ?: ( $repo_root . '/tests/l3-integration/suites' );
$suite_files = glob( rtrim( $suites_dir, '/' ) . '/*Test.php' );
if ( ! is_array( $suite_files ) || empty( $suite_files ) ) {
	fwrite( STDERR, "FAIL: No L3 integration test files discovered under {$suites_dir}/*Test.php\n" );
	exit( 1 );
}
sort( $suite_files );

$wp_url       = "http://127.0.0.1:{$wp_port}";
$stub_url     = "http://127.0.0.1:{$stub_port}";
$storage_mode = defined( 'EBANX_L3_STORAGE_MODE' ) ? EBANX_L3_STORAGE_MODE : 'unknown';

$passed     = 0;
$failed     = 0;
$skipped    = 0;
$assertions = 0;

foreach ( $suite_files as $file ) {
	$before = get_declared_classes();
	require_once $file;
	$after = array_diff( get_declared_classes(), $before );

	foreach ( $after as $class ) {
		if ( ! is_subclass_of( $class, 'EBANX_L3_Test_Case' ) ) {
			continue;
		}
		$methods = array_filter(
			get_class_methods( $class ),
			function ( $m ) {
				return 0 === strpos( $m, 'test' );
			}
		);
		sort( $methods );

		foreach ( $methods as $method ) {
			$instance = new $class( $wp_url, $stub_url, $state_dir, $storage_mode );
			try {
				$instance->runSetUp();
				$instance->$method();
				$instance->runTearDown();
				if ( 0 === $instance->assertions ) {
					throw new EBANX_L3_Assertion_Failed( 'Zero assertions executed (fail-closed)' );
				}
				$passed++;
				$assertions += $instance->assertions;
				echo "PASS {$class}::{$method}\n";
			} catch ( EBANX_L3_Skipped $e ) {
				try {
					$instance->runTearDown();
				} catch ( Throwable $ignored ) {
				}
				$skipped++;
				echo "SKIP {$class}::{$method}: {$e->getMessage()}\n";
			} catch ( Throwable $e ) {
				try {
					$instance->runTearDown();
				} catch ( Throwable $ignored ) {
				}
				$failed++;
				fwrite( STDERR, "FAIL {$class}::{$method}: {$e->getMessage()}\n" );
			}
		}
	}
}

$total       = $passed + $failed + $skipped;
$allow_skips = '1' === (string) getenv( 'EBANX_L3_ALLOW_SKIPS' );
if ( 0 === $total ) {
	fwrite( STDERR, "FAIL: Zero L3 test methods executed (fail-closed)\n" );
	exit( 1 );
}
if ( 0 === $passed || 0 === $assertions ) {
	fwrite( STDERR, "FAIL: Zero passing L3 tests or zero assertions executed (passed={$passed}, skipped={$skipped}, assertions={$assertions}) (fail-closed)\n" );
	exit( 1 );
}
if ( $skipped > 0 && ! $allow_skips ) {
	fwrite( STDERR, "FAIL: Unexpected skipped L3 tests ({$skipped}) (fail-closed; set EBANX_L3_ALLOW_SKIPS=1 to allow)\n" );
	exit( 1 );
}

// Collect HTTP plugin warnings, doing_it_wrong notices, and unexpected egress violations.
$read_jsonl = function ( $path ) {
	if ( ! file_exists( $path ) ) {
		return array();
	}
	$out = array();
	foreach ( file( $path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES ) as $line ) {
		$row = json_decode( $line, true );
		if ( is_array( $row ) ) {
			$out[] = $row;
		}
	}
	return $out;
};

$http_plugin_warnings = $read_jsonl( $state_dir . '/plugin-warnings.jsonl' );
$all_plugin_warnings  = array_merge( $cli_plugin_warnings, $http_plugin_warnings );
$doing_it_wrong       = $read_jsonl( $state_dir . '/doing-it-wrong.jsonl' );
$wpdb_prepare_diw     = array_values(
	array_filter(
		$doing_it_wrong,
		function ( $entry ) {
			return isset( $entry['function'] ) && false !== stripos( $entry['function'], 'wpdb::prepare' );
		}
	)
);
$egress_violations = $read_jsonl( $state_dir . '/egress-violations.jsonl' );

foreach ( $all_plugin_warnings as $w ) {
	fwrite( STDERR, sprintf( "PLUGIN WARNING [%s]: [%d] %s in %s:%d\n", $w['sapi'], $w['severity'], $w['message'], $w['file'], $w['line'] ) );
}
foreach ( $wpdb_prepare_diw as $d ) {
	fwrite( STDERR, sprintf( "DOING_IT_WRONG [%s]: %s\n", $d['function'], $d['message'] ) );
}
foreach ( $egress_violations as $v ) {
	fwrite( STDERR, sprintf( "UNEXPECTED EGRESS VIOLATION [%s]: %s\n", $v['transport'], $v['url'] ) );
}

global $wp_version;
$wc_version = defined( 'WC_VERSION' ) ? WC_VERSION : 'unknown';
$commit_sha = trim( (string) @shell_exec( 'git -C ' . escapeshellarg( $repo_root ) . ' rev-parse --short HEAD 2>/dev/null' ) );
$duration   = round( microtime( true ) - $start_time, 2 );

echo sprintf(
	"L3 integration: commit=%s PHP=%s WP=%s WC=%s storage=%s tests=%d passed=%d failed=%d skipped=%d assertions=%d plugin_warnings=%d wpdb_prepare_diw=%d egress_violations=%d duration=%ss\n",
	$commit_sha ? $commit_sha : 'unknown',
	PHP_VERSION,
	$wp_version,
	$wc_version,
	$storage_mode,
	$total,
	$passed,
	$failed,
	$skipped,
	$assertions,
	count( $all_plugin_warnings ),
	count( $wpdb_prepare_diw ),
	count( $egress_violations ),
	$duration
);

if ( $failed > 0 || 0 === $passed || 0 === $assertions || ( $skipped > 0 && ! $allow_skips ) || count( $all_plugin_warnings ) > 0 || count( $wpdb_prepare_diw ) > 0 || count( $egress_violations ) > 0 ) {
	exit( 1 );
}
exit( 0 );
