<?php
/**
 * Deterministic loopback EBANX API stub server for Verification Stack L3.
 *
 * Served via: php -S 127.0.0.1:<port> tests/l3-integration/stub-server.php
 *
 * Records every received request to $state_dir/requests.jsonl so negative-path
 * tests can assert zero outbound EBANX calls, and supports per-test scenario
 * overrides via $state_dir/scenario.json.
 */

$state_dir = getenv( 'EBANX_L3_STUB_STATE_DIR' );
if ( ! $state_dir ) {
	$state_dir = sys_get_temp_dir() . '/ebanx-l3-stub';
}
if ( ! is_dir( $state_dir ) ) {
	mkdir( $state_dir, 0777, true );
}

$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( $_SERVER['REQUEST_METHOD'] ) : 'GET';
$uri    = isset( $_SERVER['REQUEST_URI'] ) ? $_SERVER['REQUEST_URI'] : '/';
$parsed = parse_url( $uri );
$path   = isset( $parsed['path'] ) ? $parsed['path'] : '/';
$query  = array();
if ( isset( $parsed['query'] ) ) {
	parse_str( $parsed['query'], $query );
}

if ( '/__l3/health' === $path ) {
	header( 'Content-Type: application/json' );
	echo json_encode( array( 'status' => 'ok' ) );
	return true;
}

$raw_body = file_get_contents( 'php://input' );
$body     = json_decode( $raw_body, true );
if ( ! is_array( $body ) ) {
	$body = array();
}

$headers = array();
foreach ( $_SERVER as $key => $value ) {
	if ( 0 === strpos( $key, 'HTTP_' ) ) {
		$header_name             = str_replace( '_', '-', strtolower( substr( $key, 5 ) ) );
		$headers[ $header_name ] = $value;
	}
}

$record = array(
	'timestamp' => microtime( true ),
	'method'    => $method,
	'path'      => $path,
	'query'     => $query,
	'body'      => $body,
	'raw_body'  => $raw_body,
	'headers'   => $headers,
);
file_put_contents(
	$state_dir . '/requests.jsonl',
	json_encode( $record ) . "\n",
	FILE_APPEND | LOCK_EX
);

// Check per-test scenario override.
$scenario_file = $state_dir . '/scenario.json';
if ( file_exists( $scenario_file ) ) {
	$scenario = json_decode( file_get_contents( $scenario_file ), true );
	if ( is_array( $scenario ) ) {
		$matched = null;
		if ( isset( $scenario[ $path ] ) ) {
			$matched = $scenario[ $path ];
		} elseif ( isset( $scenario['*'] ) ) {
			$matched = $scenario['*'];
		}
		if ( is_array( $matched ) ) {
			$http_code = isset( $matched['http_code'] ) ? (int) $matched['http_code'] : 200;
			$ctype     = isset( $matched['content_type'] ) ? $matched['content_type'] : 'application/json';
			http_response_code( $http_code );
			header( 'Content-Type: ' . $ctype );
			if ( isset( $matched['raw'] ) ) {
				echo $matched['raw'];
			} else {
				echo json_encode( isset( $matched['body'] ) ? $matched['body'] : $matched );
			}
			return true;
		}
	}
}

$scheme_host = 'http://' . ( isset( $_SERVER['HTTP_HOST'] ) ? $_SERVER['HTTP_HOST'] : '127.0.0.1:18081' );

// Print / voucher HTML endpoint.
if ( 0 === strpos( $path, '/print' ) ) {
	$hash = isset( $query['hash'] ) ? preg_replace( '/[^a-zA-Z0-9_-]/', '', (string) $query['hash'] ) : 'stubhash';
	header( 'Content-Type: text/html; charset=UTF-8' );
	// Minimal 1x1 transparent PNG data URI to exercise CSP img-src data: handling.
	$pixel = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=';
	echo '<!doctype html><html><head><title>EBANX Voucher ' . $hash . '</title></head><body>';
	echo '<div class="ebanx-stub-voucher" data-hash="' . $hash . '">';
	echo '<img class="barcode" src="' . $pixel . '" alt="barcode" />';
	echo '<p>Voucher Hash: ' . $hash . '</p>';
	echo '</div></body></html>';
	return true;
}

header( 'Content-Type: application/json' );

if ( '/ws/direct' === $path ) {
	$payment_req = isset( $body['payment'] ) && is_array( $body['payment'] ) ? $body['payment'] : array();
	$type_code   = isset( $payment_req['payment_type_code'] ) ? strtolower( (string) $payment_req['payment_type_code'] ) : 'creditcard';
	$mpc         = isset( $payment_req['merchant_payment_code'] ) ? (string) $payment_req['merchant_payment_code'] : 'l3-' . uniqid();
	$hash        = 'l3_' . substr( md5( $type_code . '|' . $mpc . '|' . microtime( true ) ), 0, 32 );
	$is_card     = in_array( $type_code, array( 'creditcard', 'debitcard', 'visa', 'mastercard', 'amex', 'elo', 'hipercard', 'diners', 'discover', 'carnet' ), true );
	$status      = $is_card ? 'CO' : 'PE';
	$print_url   = $scheme_host . '/print/?hash=' . $hash;

	$payment = array(
		'hash'                  => $hash,
		'pin'                   => '123456789',
		'merchant_payment_code' => $mpc,
		'order_number'          => isset( $payment_req['order_number'] ) ? $payment_req['order_number'] : null,
		'status'                => $status,
		'status_date'           => gmdate( 'Y-m-d H:i:s' ),
		'open_date'             => gmdate( 'Y-m-d H:i:s' ),
		'confirm_date'          => $is_card ? gmdate( 'Y-m-d H:i:s' ) : null,
		'amount_br'             => isset( $payment_req['amount_total'] ) ? (string) $payment_req['amount_total'] : '100.00',
		'amount_ext'            => isset( $payment_req['amount_total'] ) ? (string) $payment_req['amount_total'] : '100.00',
		'amount_iof'            => '0.00',
		'currency_rate'         => '1.0000',
		'currency_ext'          => isset( $payment_req['currency_code'] ) ? (string) $payment_req['currency_code'] : 'BRL',
		'due_date'              => gmdate( 'Y-m-d', strtotime( '+3 days' ) ),
		'instalments'           => isset( $payment_req['instalments'] ) ? (string) $payment_req['instalments'] : '1',
		'payment_type_code'     => $type_code,
		'pre_approved'          => $is_card,
		'capture_available'     => false,
		'redirect_url'          => $print_url,
		'boleto_url'            => $print_url,
		'boleto_barcode'        => '34191760071244348372714245740007871600000004881',
		'boleto_barcode_raw'    => '34198716000000048811760012443483721424574000',
		'oxxo_url'              => $print_url,
		'spei_url'              => $print_url,
		'baloto_url'            => $print_url,
		'cip_url'               => $print_url,
		'cip_code'              => '1234567',
		'voucher_url'           => $print_url,
		'pix_url'               => $print_url,
		'pix_qr_code'           => '00020126580014br.gov.bcb.pix0136l3-stub-qr-code',
		'pix'                   => array(
			'qr_code_value' => '00020126580014br.gov.bcb.pix0136l3-stub-qr-code',
			'qr_code_image' => 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==',
		),
	);

	echo json_encode(
		array(
			'status'       => 'SUCCESS',
			'redirect_url' => $print_url,
			'payment'      => $payment,
		)
	);
	return true;
}

if ( '/ws/request' === $path ) {
	$mpc  = isset( $body['merchant_payment_code'] ) ? (string) $body['merchant_payment_code'] : 'l3-pbl-' . uniqid();
	$hash = 'l3_pbl_' . substr( md5( $mpc . '|' . microtime( true ) ), 0, 28 );
	echo json_encode(
		array(
			'status'       => 'SUCCESS',
			'redirect_url' => $scheme_host . '/print/?hash=' . $hash,
			'payment'      => array(
				'hash'                  => $hash,
				'merchant_payment_code' => $mpc,
				'status'                => 'OP',
				'redirect_url'          => $scheme_host . '/print/?hash=' . $hash,
			),
		)
	);
	return true;
}

if ( '/ws/capture' === $path ) {
	$hash = isset( $query['hash'] ) ? (string) $query['hash'] : 'l3_captured_hash';
	echo json_encode(
		array(
			'status'  => 'SUCCESS',
			'payment' => array(
				'hash'   => $hash,
				'status' => 'CO',
			),
		)
	);
	return true;
}

if ( '/ws/cancel' === $path ) {
	$hash = isset( $query['hash'] ) ? (string) $query['hash'] : 'l3_cancelled_hash';
	echo json_encode(
		array(
			'status'  => 'SUCCESS',
			'payment' => array(
				'hash'   => $hash,
				'status' => 'CA',
			),
		)
	);
	return true;
}

if ( '/ws/refund' === $path ) {
	$hash   = isset( $query['hash'] ) ? (string) $query['hash'] : 'l3_refund_hash';
	$amount = isset( $query['amount'] ) ? (string) $query['amount'] : '10.00';
	echo json_encode(
		array(
			'status'  => 'SUCCESS',
			'refund'  => array(
				'id'          => 9001,
				'status'      => 'PE',
				'amount_ext'  => $amount,
				'description' => isset( $query['description'] ) ? (string) $query['description'] : 'L3 stub refund',
			),
			'payment' => array(
				'hash'    => $hash,
				'status'  => 'CO',
				'refunds' => array(
					array(
						'id'          => 9001,
						'status'      => 'PE',
						'amount_ext'  => $amount,
						'description' => isset( $query['description'] ) ? (string) $query['description'] : 'L3 stub refund',
					),
				),
			),
		)
	);
	return true;
}

if ( '/ws/query' === $path ) {
	$hash = isset( $query['hash'] ) ? (string) $query['hash'] : 'l3_query_hash';
	echo json_encode(
		array(
			'status'  => 'SUCCESS',
			'payment' => array(
				'hash'              => $hash,
				'status'            => 'CO',
				'payment_type_code' => 'boleto',
				'boleto_url'        => $scheme_host . '/print/?hash=' . $hash,
			),
		)
	);
	return true;
}

if ( '/ws/exchange' === $path ) {
	echo json_encode(
		array(
			'status'        => 'SUCCESS',
			'currency_rate' => array(
				'code'      => isset( $query['currency_code'] ) ? (string) $query['currency_code'] : 'USD',
				'base_code' => isset( $query['currency_base_code'] ) ? (string) $query['currency_base_code'] : 'BRL',
				'name'      => 'USD to BRL',
				'rate'      => '5.2500',
			),
		)
	);
	return true;
}

if ( 0 === strpos( $path, '/ws/merchantIntegrationProperties/' ) ) {
	echo json_encode(
		array(
			'status' => 'SUCCESS',
			'valid'  => true,
		)
	);
	return true;
}

http_response_code( 404 );
echo json_encode(
	array(
		'status'         => 'ERROR',
		'status_code'    => 'L3-STUB-404',
		'status_message' => 'Unhandled L3 stub path: ' . $path,
	)
);
return true;
