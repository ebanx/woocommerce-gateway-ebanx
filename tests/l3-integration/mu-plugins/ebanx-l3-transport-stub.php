<?php
/**
 * L3 Integration Must-Use Plugin:
 * 1. Intercepts Ebanx\Benjamin\Services\Http\curl_* at the real ext-curl seam,
 *    rewriting EBANX hosts to the local 127.0.0.1 loopback stub and failing closed
 *    on any non-loopback destination.
 * 2. Intercepts WP_Http (pre_http_request) and fails closed on any non-loopback host.
 * 3. Records any plugin-originated PHP warnings/deprecations and wpdb::prepare
 *    doing_it_wrong notices across both CLI and HTTP requests.
 */

namespace Ebanx\Benjamin\Services\Http {
	function ebanx_l3_state_dir() {
		if ( defined( 'EBANX_L3_STUB_STATE_DIR' ) && EBANX_L3_STUB_STATE_DIR ) {
			return EBANX_L3_STUB_STATE_DIR;
		}
		$env = getenv( 'EBANX_L3_STUB_STATE_DIR' );
		return $env ? $env : sys_get_temp_dir() . '/ebanx-l3-stub';
	}

	function ebanx_l3_stub_origin() {
		$port = defined( 'EBANX_L3_STUB_PORT' ) ? (int) EBANX_L3_STUB_PORT : (int) getenv( 'EBANX_L3_STUB_PORT' );
		if ( $port <= 0 ) {
			$port = 18081;
		}
		return 'http://127.0.0.1:' . $port;
	}

	function ebanx_l3_record_egress_violation( $transport, $url ) {
		$dir = ebanx_l3_state_dir();
		if ( ! is_dir( $dir ) ) {
			@mkdir( $dir, 0777, true );
		}
		$entry = array(
			'timestamp' => microtime( true ),
			'transport' => $transport,
			'url'       => (string) $url,
		);
		@file_put_contents(
			$dir . '/egress-violations.jsonl',
			json_encode( $entry ) . "\n",
			FILE_APPEND | LOCK_EX
		);
	}

	function ebanx_l3_rewrite_or_block_url( $url ) {
		$parsed = parse_url( (string) $url );
		$host   = isset( $parsed['host'] ) ? strtolower( $parsed['host'] ) : '';

		if ( '127.0.0.1' === $host || 'localhost' === $host ) {
			return (string) $url;
		}

		$allowed_stub_hosts = array(
			'sandbox.ebanxpay.com',
			'api.ebanxpay.com',
			'sandbox.ebanx.com',
			'api.ebanx.com',
			'print.ebanx.com',
		);

		if ( in_array( $host, $allowed_stub_hosts, true ) ) {
			$path  = isset( $parsed['path'] ) ? $parsed['path'] : '/';
			$query = isset( $parsed['query'] ) && '' !== $parsed['query'] ? '?' . $parsed['query'] : '';
			return ebanx_l3_stub_origin() . $path . $query;
		}

		ebanx_l3_record_egress_violation( 'benjamin-curl', $url );
		throw new \RuntimeException( 'EBANX L3 Egress Guard blocked outbound cURL to: ' . (string) $url );
	}

	function curl_init( $url = null ) {
		if ( null !== $url ) {
			$url = ebanx_l3_rewrite_or_block_url( $url );
			return \curl_init( $url );
		}
		return \curl_init();
	}

	function curl_setopt( $handle, $option, $value ) {
		if ( CURLOPT_URL === $option ) {
			$value = ebanx_l3_rewrite_or_block_url( $value );
		}
		return \curl_setopt( $handle, $option, $value );
	}

	function curl_exec( $handle ) {
		return \curl_exec( $handle );
	}

	function curl_getinfo( $handle, $option = null ) {
		if ( null === $option ) {
			return \curl_getinfo( $handle );
		}
		return \curl_getinfo( $handle, $option );
	}

	function curl_close( $handle ) {
		if ( PHP_VERSION_ID < 80000 ) {
			\curl_close( $handle );
		}
	}
}

namespace {
	if ( function_exists( 'add_filter' ) ) {
		// Fail closed on any non-loopback WP_Http request.
		add_filter(
			'pre_http_request',
			function ( $preempt, $parsed_args, $url ) {
				$parsed = parse_url( (string) $url );
				$host   = isset( $parsed['host'] ) ? strtolower( $parsed['host'] ) : '';
				if ( '127.0.0.1' === $host || 'localhost' === $host ) {
					return $preempt;
				}
				\Ebanx\Benjamin\Services\Http\ebanx_l3_record_egress_violation( 'wp-http', $url );
				return new \WP_Error(
					'ebanx_l3_egress_blocked',
					'EBANX L3 Egress Guard blocked outbound WP_Http request to: ' . (string) $url
				);
			},
			PHP_INT_MAX,
			3
		);
	}

	if ( function_exists( 'add_action' ) ) {
		// Record any wpdb::prepare (or plugin) doing_it_wrong notices.
		add_action(
			'doing_it_wrong_run',
			function ( $function_name, $message, $version ) {
				$dir = \Ebanx\Benjamin\Services\Http\ebanx_l3_state_dir();
				if ( ! is_dir( $dir ) ) {
					@mkdir( $dir, 0777, true );
				}
				$entry = array(
					'timestamp' => microtime( true ),
					'function'  => (string) $function_name,
					'message'   => (string) $message,
					'version'   => (string) $version,
				);
				@file_put_contents(
					$dir . '/doing-it-wrong.jsonl',
					json_encode( $entry ) . "\n",
					FILE_APPEND | LOCK_EX
				);
			},
			10,
			3
		);
	}

	// Capture plugin-originated PHP warnings/deprecations in HTTP requests too.
	if ( 'cli' !== PHP_SAPI && defined( 'EBANX_L3_PLUGIN_REALPATH' ) ) {
		$ebanx_l3_plugin_root = rtrim( EBANX_L3_PLUGIN_REALPATH, '/' ) . '/';
		set_error_handler(
			function ( $severity, $message, $file, $line ) use ( $ebanx_l3_plugin_root ) {
				if ( 0 === ( error_reporting() & $severity ) ) {
					return false;
				}
				$real_file = realpath( (string) $file );
				if ( false === $real_file ) {
					$real_file = (string) $file;
				}
				if ( 0 === strpos( $real_file, $ebanx_l3_plugin_root )
					&& 0 !== strpos( $real_file, $ebanx_l3_plugin_root . 'vendor/' )
					&& 0 !== strpos( $real_file, $ebanx_l3_plugin_root . 'tests/' )
				) {
					$dir = \Ebanx\Benjamin\Services\Http\ebanx_l3_state_dir();
					if ( ! is_dir( $dir ) ) {
						@mkdir( $dir, 0777, true );
					}
					$entry = array(
						'timestamp' => microtime( true ),
						'severity'  => (int) $severity,
						'message'   => (string) $message,
						'file'      => substr( $real_file, strlen( $ebanx_l3_plugin_root ) ),
						'line'      => (int) $line,
						'sapi'      => PHP_SAPI,
					);
					@file_put_contents(
						$dir . '/plugin-warnings.jsonl',
						json_encode( $entry ) . "\n",
						FILE_APPEND | LOCK_EX
					);
				}
				return false;
			}
		);
	}
}
