<?php

use EBANX\Plugin\Services\WC_EBANX_Environment;

class EnvironmentTest extends EBANX_L2_TestCase {
	public function testExtractVersionNumberFromStrings() {
		$ref = new ReflectionClass( 'EBANX\\Plugin\\Services\\WC_EBANX_Environment' );
		$env = $ref->newInstanceWithoutConstructor();

		$this->assertSame( '6.8.0', $env->extract_version_number_from( 'Linux 6.8.0-generic' ) );
		$this->assertSame( 'Unknown', $env->extract_version_number_from( 'no-version-here' ) );
	}

	public function testCliConstructorHandlesMissingAndPresentServerNameWithoutWarnings() {
		if ( ! class_exists( 'mysqli' ) ) {
			$this->markTestSkipped( 'ext-mysqli is not loaded in this PHP runtime' );
		}

		$had_server_name = isset( $_SERVER['SERVER_NAME'] );
		$orig_server     = $had_server_name ? $_SERVER['SERVER_NAME'] : null;

		if ( function_exists( 'mysqli_report' ) ) {
			mysqli_report( MYSQLI_REPORT_OFF );
		}

		// Narrowly allow only the expected localhost mysqli connection warning in L2 (no DB server).
		// Any other warning (e.g., Undefined variable $web_server) still fails the test run.
		$GLOBALS['ebanx_l2_expected_warning_filter'] = function ( $severity, $message ) {
			return false !== strpos( $message, 'mysqli::__construct()' );
		};

		try {
			unset( $_SERVER['SERVER_NAME'] );
			$env_without_server = new WC_EBANX_Environment();
			$this->assertSame( null, $env_without_server->web_server );
			$this->assertSame( PHP_VERSION, $env_without_server->interpreter->version );

			$_SERVER['SERVER_NAME'] = 'cli.example.test';
			$env_with_server        = new WC_EBANX_Environment();
			$this->assertTrue( is_object( $env_with_server->web_server ) );
			$this->assertSame( 'cli.example.test', $env_with_server->web_server->name );
			$this->assertSame( PHP_SAPI, $env_with_server->web_server->version );
		} finally {
			$GLOBALS['ebanx_l2_expected_warning_filter'] = null;
			if ( $had_server_name ) {
				$_SERVER['SERVER_NAME'] = $orig_server;
			} else {
				unset( $_SERVER['SERVER_NAME'] );
			}
		}
	}
}
