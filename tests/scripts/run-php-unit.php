<?php
/**
 * L2 PHP unit test runner.
 * Runs under E_ALL, fails closed on empty discovery or zero-assertion tests,
 * tracks explicit skips separately, and fails on any unexpected plugin warning,
 * notice, or deprecation.
 */

error_reporting( E_ALL );
ini_set( 'display_errors', '1' );

$root                                         = realpath( __DIR__ . '/../..' );
$warnings                                     = array();
$GLOBALS['ebanx_l2_expected_warning_filter'] = null;

set_error_handler(
	function ( $severity, $message, $file, $line ) use ( &$warnings, $root ) {
		if ( 0 === ( error_reporting() & $severity ) ) {
			return false;
		}
		if ( is_callable( $GLOBALS['ebanx_l2_expected_warning_filter'] ) ) {
			$expected = call_user_func( $GLOBALS['ebanx_l2_expected_warning_filter'], $severity, $message, $file, $line );
			if ( true === $expected ) {
				return true;
			}
		}
		if ( false !== strpos( $file, $root ) && false === strpos( $file, $root . '/vendor/' ) ) {
			$warnings[] = sprintf( '[%d] %s in %s:%d', $severity, $message, str_replace( $root . '/', '', $file ), $line );
		}
		return false;
	}
);

require_once $root . '/tests/l2-php/bootstrap.php';

$start      = microtime( true );
$test_files = glob( $root . '/tests/l2-php/*Test.php' );
if ( ! is_array( $test_files ) || empty( $test_files ) ) {
	fwrite( STDERR, "FAIL: No L2 PHP test files discovered under tests/l2-php/*Test.php\n" );
	exit( 1 );
}
sort( $test_files );

$passed     = 0;
$failed     = 0;
$skipped    = 0;
$assertions = 0;

foreach ( $test_files as $file ) {
	require_once $file;
	$class_name = basename( $file, '.php' );
	$methods    = get_class_methods( $class_name );
	foreach ( $methods as $method ) {
		if ( 0 !== strpos( $method, 'test' ) ) {
			continue;
		}
		$instance                                    = new $class_name();
		$GLOBALS['ebanx_l2_expected_warning_filter'] = null;
		try {
			$instance->setUp();
			$instance->$method();
			if ( 0 === $instance->assertions ) {
				throw new EBANX_L2_Assertion_Failed( 'Zero assertions executed (fail-closed)' );
			}
			$passed++;
			$assertions += $instance->assertions;
			echo "PASS {$class_name}::{$method}\n";
		} catch ( EBANX_L2_Skipped $e ) {
			$skipped++;
			$assertions += $instance->assertions;
			echo "SKIP {$class_name}::{$method}: {$e->getMessage()}\n";
		} catch ( \Throwable $e ) {
			$failed++;
			$assertions += $instance->assertions;
			fwrite( STDERR, "FAIL {$class_name}::{$method}: {$e->getMessage()}\n" );
		} finally {
			$GLOBALS['ebanx_l2_expected_warning_filter'] = null;
		}
	}
}

$total = $passed + $failed + $skipped;
if ( 0 === $total ) {
	fwrite( STDERR, "FAIL: Zero test methods executed (fail-closed)\n" );
	exit( 1 );
}

$elapsed = round( microtime( true ) - $start, 2 );
echo sprintf(
	"L2 PHP unit: PHP=%s tests=%d passed=%d failed=%d skipped=%d assertions=%d plugin_warnings=%d duration=%ss\n",
	PHP_VERSION,
	$total,
	$passed,
	$failed,
	$skipped,
	$assertions,
	count( $warnings ),
	$elapsed
);

if ( ! empty( $warnings ) ) {
	foreach ( $warnings as $w ) {
		fwrite( STDERR, "PLUGIN WARNING: {$w}\n" );
	}
	exit( 1 );
}

if ( $failed > 0 ) {
	exit( 1 );
}
