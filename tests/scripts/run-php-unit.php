<?php
/**
 * L2 PHP unit test runner.
 * Runs under E_ALL and fails on any plugin PHP warning, notice, or deprecation.
 */

error_reporting( E_ALL );
ini_set( 'display_errors', '1' );

$root     = realpath( __DIR__ . '/../..' );
$warnings = array();

set_error_handler(
	function ( $severity, $message, $file, $line ) use ( &$warnings, $root ) {
		if ( 0 === ( error_reporting() & $severity ) ) {
			return false;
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
sort( $test_files );

$passed     = 0;
$failed     = 0;
$assertions = 0;

foreach ( $test_files as $file ) {
	require_once $file;
	$class_name = basename( $file, '.php' );
	$methods    = get_class_methods( $class_name );
	foreach ( $methods as $method ) {
		if ( 0 !== strpos( $method, 'test' ) ) {
			continue;
		}
		$instance = new $class_name();
		try {
			$instance->setUp();
			$instance->$method();
			$passed++;
			$assertions += $instance->assertions;
			echo "PASS {$class_name}::{$method}\n";
		} catch ( \Throwable $e ) {
			$failed++;
			$assertions += $instance->assertions;
			fwrite( STDERR, "FAIL {$class_name}::{$method}: {$e->getMessage()}\n" );
		}
	}
}

$elapsed = round( microtime( true ) - $start, 2 );
echo sprintf(
	"L2 PHP unit: PHP=%s tests=%d passed=%d failed=%d assertions=%d plugin_warnings=%d duration=%ss\n",
	PHP_VERSION,
	$passed + $failed,
	$passed,
	$failed,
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
