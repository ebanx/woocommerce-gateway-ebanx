<?php
/**
 * Self-test fixtures for tests/scripts/check-dynamic-properties.php.
 * Verifies both negative cases (undeclared setter parameter / undeclared property
 * must fail with non-zero exit) and positive controls (declared, multi-declared,
 * and inherited properties must pass with exit 0).
 */

$scanner = __DIR__ . '/check-dynamic-properties.php';
$tmp     = sys_get_temp_dir() . '/ebanx-dynprop-test-' . uniqid( '', true );
if ( ! mkdir( $tmp, 0700, true ) ) {
	fwrite( STDERR, "Failed to create temp fixture directory.\n" );
	exit( 1 );
}

$run_scanner = function ( $dir ) use ( $scanner ) {
	$cmd        = escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $scanner ) . ' ' . escapeshellarg( $dir ) . ' 2>&1';
	$output     = array();
	$exit_code  = 0;
	exec( $cmd, $output, $exit_code );
	return array( $exit_code, implode( "\n", $output ) );
};

$cleanup = function ( $dir ) use ( &$cleanup ) {
	if ( ! is_dir( $dir ) ) {
		return;
	}
	foreach ( scandir( $dir ) as $entry ) {
		if ( '.' === $entry || '..' === $entry ) {
			continue;
		}
		$full = $dir . '/' . $entry;
		if ( is_dir( $full ) ) {
			$cleanup( $full );
		} else {
			unlink( $full );
		}
	}
	rmdir( $dir );
};

$failures = array();
$checks   = 0;

try {
	// Case 1 (negative): method parameter name matches undeclared property assigned on $this.
	$neg_param_dir = $tmp . '/neg-param';
	mkdir( $neg_param_dir, 0700, true );
	file_put_contents(
		$neg_param_dir . '/BadSetter.php',
		"<?php\nclass BadSetter {\n\tpublic function setToken( \$token ) {\n\t\t\$this->token = \$token;\n\t}\n}\n"
	);
	list( $code, $out ) = $run_scanner( $neg_param_dir );
	$checks++;
	if ( 0 === $code || false === strpos( $out, 'BadSetter::$token' ) ) {
		$failures[] = "Expected negative setter-parameter fixture to fail with BadSetter::\$token, got exit={$code} output={$out}";
	}

	// Case 2 (negative): undeclared property without matching parameter.
	$neg_plain_dir = $tmp . '/neg-plain';
	mkdir( $neg_plain_dir, 0700, true );
	file_put_contents(
		$neg_plain_dir . '/BadDynamic.php',
		"<?php\nclass BadDynamic {\n\tpublic function run() {\n\t\t\$this->ghost = true;\n\t}\n}\n"
	);
	list( $code, $out ) = $run_scanner( $neg_plain_dir );
	$checks++;
	if ( 0 === $code || false === strpos( $out, 'BadDynamic::$ghost' ) ) {
		$failures[] = "Expected negative plain dynamic-property fixture to fail with BadDynamic::\$ghost, got exit={$code} output={$out}";
	}

	// Case 3 (positive): declared, multi-declared, and inherited properties must pass.
	$pos_dir = $tmp . '/pos-valid';
	mkdir( $pos_dir, 0700, true );
	file_put_contents(
		$pos_dir . '/ValidControls.php',
		"<?php\nclass GoodParent {\n\tprotected \$inherited = null;\n}\nclass GoodChild extends GoodParent {\n\tpublic \$declared = 'ok';\n\tprivate \$first, \$second;\n\tpublic function setAll( \$declared, \$inherited, \$first, \$second ) {\n\t\t\$this->declared = \$declared;\n\t\t\$this->inherited = \$inherited;\n\t\t\$this->first = \$first;\n\t\t\$this->second = \$second;\n\t}\n}\n"
	);
	list( $code, $out ) = $run_scanner( $pos_dir );
	$checks++;
	if ( 0 !== $code || false === strpos( $out, 'violations=0' ) ) {
		$failures[] = "Expected positive controls fixture to pass with violations=0, got exit={$code} output={$out}";
	}
} finally {
	$cleanup( $tmp );
}

echo sprintf(
	"L1 dynamic-property scanner self-test: checks=%d failed=%d\n",
	$checks,
	count( $failures )
);

if ( ! empty( $failures ) ) {
	foreach ( $failures as $failure ) {
		fwrite( STDERR, "FAIL: {$failure}\n" );
	}
	exit( 1 );
}
